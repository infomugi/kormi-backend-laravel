# Uji Pasca-Redeploy — RC-1 (nginx spool) & RC-2 (endpoint MinIO)

Dokumen ini adalah prosedur acceptance yang dijalankan **setelah** perubahan di
`Dockerfile` + `docker/nginx.conf` (commit `2a29f06`, `bea99f3`) dan perubahan env Coolify
(`MINIO_ENDPOINT`) benar-benar ter-deploy.

Cara pakai: jalankan dari shell Anda sendiri (laptop atau SSH ke VPS Coolify).
Setiap langkah diberi tanda:

| Tanda | Arti |
|---|---|
| `[BACA]` | Tidak mengubah apa pun. Aman dijalankan kapan saja, juga sebelum redeploy. |
| `[TULIS-CONTAINER]` | Menulis file sementara **di dalam container** (bukan data aplikasi) dan langsung dihapus pada baris berikutnya. |
| `[TULIS-PRODUKSI]` | Membuat baris database / objek bucket nyata. **Wajib** memakai nama berprefix `qa-` dan dihapus pada bagian "Pembersihan". |

Aturan keselamatan:

- Jangan pernah menempelkan nilai `MINIO_KEY`, `MINIO_SECRET`, `APP_KEY`, atau password ke
  shell history yang di-commit, ke file laporan, atau ke chat/issue. Semua perintah di bawah
  sudah memakai filter yang meredam nilai kredensial (`<teredam>`).
- Jangan menempelkan log yang memuat `X-Amz-Signature` / `X-Amz-Credential`: itu materi
  kredensial sementara (bucket privat). Ambil host + path saja.
- Jangan menjalankan `php artisan migrate:fresh`, `db:wipe`, `cache:flush`, atau `storage:link`
  sebagai bagian dari uji ini.

Variabel yang dipakai sepanjang dokumen:

```bash
# [BACA] temukan nama container aplikasi (bukan container database/proxy)
docker ps --format '{{.Names}}\t{{.Image}}\t{{.Ports}}' | grep -iE 'kormi|php-nginx|web'
CTN="<isi-dari-hasil-di-atas>"         # contoh: kormi-web-1
SITE=https://kormibdg.id
```

---

## 0. Baseline pra-redeploy (terukur 2026-12-02, Test Engineer)

Diukur tanpa kredensial dan tanpa login, terhadap `POST /livewire-44d09c13/update`
(JSON, tanpa `_token`, tanpa cookie sesi) dan `POST /livewire-44d09c13/upload-file` (multipart).

| Ukuran body | `/update` JSON | `/upload-file` multipart | Yang menghasilkan respons |
|---|---|---|---|
| 68 B – 12,288 B | 419 | 419 | Laravel (`Page Expired`, 6.609 B) |
| 16,384 B – 65,536 B | 419 | 419 | Laravel |
| 200 KB – 2 MB | 419 | 419 | Laravel |
| 5 MB – 12,5 MB | 419 | 419 | Laravel |
| 13,6 MB | 419 | — | Laravel |
| 13,7 MB | **413** | **200** + halaman debug Laravel (206 KB) | Laravel `PostTooLargeException` |
| 50 MB | **413** (body 52,6 MB) | — | Laravel `PostTooLargeException` |

Kesimpulan baseline:

1. **RC-1 tidak lagi terukur di produksi.** Uji lama (dok `uji-produksi-register-upload-login-20261201.md`)
   mendapat **HTTP 500 + halaman nginx 170 B** pada body 12 KB. Sekarang 12 KB — dan sampai
   12,5 MB — menembus nginx dan dijawab Laravel. Tidak ada satu pun ukuran yang menghasilkan
   halaman error nginx.
2. **RC-2 masih aktif sebagai risiko, tapi belum terbukti dari markup.** markup publik
   (`/`, `/berita`, `/galeri`, `/unduhan`, `/mobile/beranda`) memuat **0** referensi `/berkas/`,
   **0** `/storage/`, dan **17** gambar `images.unsplash.com` → belum ada aset unggahan nyata
   yang bisa diambil signed URL-nya. Census endpoint (tanpa kredensial):
   `bedasdata.bandungkab.go.id` menjawab **200 text/html 1.310 B (SPA MinIO Console)** juga untuk
   path bucket → **bukan** S3 API; `bedasdataapi.bandungkab.go.id` menjawab **403 application/xml
   `<Code>AccessDenied</Code><BucketName>aplikasi-website-kormi</BucketName>`** → **ini S3 API yang benar**.
3. **RC-3 (temuan baru, penghambat nyata unggah 50 MB).** Ambang 413 jatuh tepat antara
   13.600.000 dan 13.700.000 byte → `post_max_size = 13M` (13.631.488 B), yaitu nilai
   **`public/.user.ini`** (commit `08ff1cb`), **bukan** `upload_max_filesize/post_max_size = 100M`
   dari `Dockerfile`. `public/.user.ini` juga menyetel `max_execution_time = 120`.
   Aturan aplikasi (`UnduhanKelola`, `EventKelola` = `max:51200`, 50 MB) **tidak akan pernah tercapai**
   selama file itu masih 12M/13M.
4. **`APP_DEBUG` = true di produksi.** `POST /livewire-44d09c13/js/nope.js` → HTTP 405 dengan
   halaman error Laravel 259.841 B (32 frame `vendor/`, potongan source `ValidatePostSize`, dan
   payload request ikut dicetak: body respons 52,6 MB untuk request 50 MB). Pada dua sampel tidak
   ditemukan nilai `APP_KEY`/`MINIO_*`/`password`, tetapi stack trace + refleksi payload tetap
   bocoran informasi dan pemborosan bandwidth.
5. **Status HTTP menipu pada unggah besar.** multipart > 13 MB dijawab **HTTP 200** dengan
   halaman HTML error (bukan JSON). Klien Livewire mengharapkan JSON → layar dapat terlihat
   "sukses" tanpa pesan error. Ini cocok dengan gejala yang dilaporkan pengguna.
   Terukur identik di HTTP/1.1 dan HTTP/2 (bukan artefak `Expect: 100-continue`).
6. **Layer edge.** `server: nginx` (tanpa versi) di semua respons HTTPS, tanpa `via`/`cf-ray`/
   `x-request-id`; DNS `kormibdg.id` → `187.77.114.84` = VPS Hostinger (`srv1606441.hstgr.cloud`),
   sertifikat Let's Encrypt CN=`kormibdg.id` (SAN tunggal) → tidak ada CDN. Port 80 menjawab
   `HTTP/1.1 302 → https://kormibdg.id/` dengan `Content-Length: 5` dan **tanpa** header `server`
   → ada redirector di depan yang **bukan** `docker/nginx.conf` repo (repo tidak punya redirect 80→443).
   Karena itu "nginx mana yang membalas" belum bisa dipisahkan 100% dari luar; yang terbukti
   hanyalah: **tidak ada lapisan mana pun yang gagal menampung body s.d. 12,5 MB, dan tidak ada
   lapisan yang menolak body 50 MB dengan 413 versi nginx** (413 yang muncul adalah buatan Laravel).

---

## 1. RC-2 — urutan perubahan env Coolify `[TULIS-PRODUKSI]` (config, bukan data)

Lakukan berurutan; jangan simpan sebagian.

1. Buka Coolify → aplikasi KORMI → **Variables**.
2. Ubah hanya `MINIO_ENDPOINT` menjadi `https://bedasdataapi.bandungkab.go.id`
   (host API S3, bukan host Console). **Jangan** mengubah `MINIO_SECRET`.
3. Pastikan nilai berikut (cek, jangan diketik ulang bila sudah benar):

   | Kunci | Harus |
   |---|---|
   | `MINIO_ENDPOINT` | `https://bedasdataapi.bandungkab.go.id` |
   | `STORAGE_UPLOAD_DISK` | `minio` |
   | `FILESYSTEM_DISK` | `minio` |
   | `APP_URL` | `https://kormibdg.id` |
   | `APP_ENV` | `production` |
   | `APP_DEBUG` | `false` |
   | `APP_KEY` | **tidak berubah** (kalau berubah, sesi & prefix Livewire ikut berubah) |
   | `MINIO_BUCKET` | nama bucket yang sama seperti sekarang |
   | `MINIO_REGION` | sama seperti sekarang |

   `[BACA]` Verifikasi dari container, dengan peredaman kredensial:

   ```bash
   docker exec -i "$CTN" sh -c 'env | grep -E "^(MINIO|AWS|STORAGE|FILESYSTEM|APP)_" \
     | sed -E "s/(KEY|SECRET|PASSWORD|TOKEN)=.*/\1=<teredam>/" | sort'
   ```

   `MINIO_KEY`/`MINIO_SECRET` **wajib** tampil sebagai `<teredam>`. Kalau perintah di atas
   menampilkan nilainya, jangan tempel hasilnya ke mana-mana.
4. Tekan **Redeploy** (bukan hanya Restart, supaya image dari commit terbaru benar-benar dipakai).
5. Setelah container naik, lanjut ke bagian 2 dan 3 **sebelum** melakukan unggah nyata.

## 2. RC-3 — plafon PHP (harus dibereskan sebelum uji 50 MB bisa lulus) `[TULIS-PRODUKSI]`

`public/.user.ini` (ter-commit) menimpa `conf.d/custom.ini` karena PHP-FPM memakai `.user.ini`
per direktori, dan script yang dieksekusi ada di `public/`.

- Opsi A (DISSETUJUI, sudah dikerjakan RC-3): `public/.user.ini` dinaikkan menjadi
  `upload_max_filesize = 60M`, `post_max_size = 64M`, `memory_limit = 256M`,
  `max_execution_time = 300`, `max_input_time = 300`. Angka 64M (bukan 65M) adalah keputusan
  manajer proyek; yang penting rantai tetap naik: 50 MB < 60 MB < 64 MB < 100 MB
  (`client_max_body_size`). Regresi dijaga `tests/Unit/PlafonTransportPhpUnggahanTest.php`.
- Opsi B (DITOLAK): hapus `public/.user.ini` sehingga `conf.d` (100M) berlaku. Tidak dipilih karena
  `conf.d` tidak dipakai jalur non-Docker dan kehilangan jendela penolakan sisi aplikasi.

`[BACA]` Konfirmasi nilai yang berlaku dari dalam container (nilai benar = `60M | 64M | 300`):

```bash
docker exec -i "$CTN" sh -c 'sed -n "/^;/d;/^$/d;p" /var/www/html/public/.user.ini'
docker exec -i "$CTN" sh -c 'php -r "echo ini_get(\"upload_max_filesize\"),\" | \",ini_get(\"post_max_size\"),\"\n\";"'
ls -l public/.user.ini
```

`[!]` Perangkap: `php -r` berjalan pada **SAPI cli**, dan cli **tidak membaca `.user.ini`** (terukur:
CLI host memberi `2M | 8M`, `php artisan serve` memberi nilai default php.ini, walaupun file ini ada).
Jadi baris `php -r` hanya membuktikan `conf.d/custom.ini` terpasang (100M/100M) — **bukan** bukti plafon
FPM = 60M/64M. Plafon yang benar-benar berlaku hanya terbukti lewat request HTTP.

`[UJI-BUKTI]` Pembeda ambang transport, tanpa login dan tanpa menulis objek (POST body sampah ke halaman
login; `419` = body lolos ke aplikasi lalu ditolak CSRF, `413` = ditolak sebelum aplikasi):

```bash
for N in 20000000 60000000 68000000 105000000; do
  printf '%10s -> ' "$N"
  curl -s -o /dev/null -D /tmp/h.txt -X POST "https://kormibdg.id/backend/login" \
    --data-binary "$(head -c "$N" /dev/zero | tr '\0' 'a')" \
    -H 'Content-Type: application/x-www-form-urlencoded' -w '%{http_code} %{content_type}\n'
  grep -ci 'set-cookie' /tmp/h.txt
done
```

Setelah RC-3 yang benar: `20.000.000` dan `60.000.000` → **419** (lolos transport); `68.000.000` →
**413 dengan `Set-Cookie`** (Laravel `ValidatePostSize`, ambang 64 × 1048576 = 67.108.864 byte);
`105.000.000` → **413 tanpa `Set-Cookie`** dan body ±170 byte (nginx, `client_max_body_size 100M`).
Sebelum RC-3 ambang 413 aplikasi ada di 13.631.488 byte.

Catatan: perubahan pada `.user.ini` yang sudah berjalan punya cache `user_ini.cache_ttl` (bawaan
300 detik) — setelah redeploy biasanya bersih, tapi bila hasil uji lama muncul, tunggu 5 menit
atau restart container.

## 3. RC-1 — diagnostik in-container: bedakan sebab gagal tulis spool

`[BACA]` Semua perintah berikut hanya membaca.

```bash
# 3.1 Konfigurasi nginx yang benar-benar terpasang di image (bukti commit mana yang jalan)
docker exec -u root -i "$CTN" sh -c 'grep -nE "client_body_buffer_size|client_max_body_size|_temp_path" /etc/nginx/http.d/default.conf'
# harapan: 5 baris *_temp_path + client_body_buffer_size 1m + client_max_body_size 100M
docker exec -u root -i "$CTN" sh -c 'grep -nE "^[[:space:]]*user[[:space:]]" /etc/nginx/nginx.conf'

# 3.2 uid master & worker nginx (menentukan apakah direktif "user" dipakai)
docker exec -u root -i "$CTN" sh -c 'ps -o pid,user,args | grep -E "nginx|php-fpm" | grep -v grep'
docker exec -i "$CTN" sh -c 'id; id nginx 2>/dev/null; id www-data 2>/dev/null'

# 3.3 izin direktori spool (induk + lima daun)
docker exec -u root -i "$CTN" sh -c 'stat -c "%a %U:%G %n" /var/lib/nginx /var/lib/nginx/tmp /var/lib/nginx/tmp/* 2>&1'
# harapan: /var/lib/nginx 755, /var/lib/nginx/tmp 1777, kelima daun 1777 (atau minimal dapat ditulis uid worker)

# 3.4 log error nginx: pisahkan errno
docker exec -u root -i "$CTN" sh -c 'tail -n 200 /var/log/nginx/error.log 2>/dev/null | grep -iE "client_body|mkdir|open\(\)|No such|Permission|space left|Read-only" | tail -20'
docker logs --tail 300 "$CTN" 2>&1 | grep -iE "nginx: \[emerg\]|nginx: \[error\]|client_body|no space|read-only" | tail -20

# 3.5 ruang disk & inode (ENOSPC) + apakah path-nya read-only/tmpfs
docker exec -u root -i "$CTN" sh -c 'df -h /var/lib/nginx /var/www/html/storage /tmp; df -i /var/lib/nginx /var/www/html/storage /tmp'
docker exec -u root -i "$CTN" sh -c 'mount | grep -E " /var/lib/nginx| /var/www/html/storage| /tmp " || echo "(tidak ada mount khusus di path itu)"'
```

Tabel baca sebab (pesan nginx → makna → tindakan):

| Teks di log | errno | Arti | Tindakan |
|---|---|---|---|
| `open() "/var/lib/nginx/tmp/client_body/00000000NN" failed (13: Permission denied)` | 13 | induk/leaf tidak dapat ditulis uid worker | RC-1: perbaiki izin (`chmod 1777` pada leaf, `0755` induk) lewat build, reload |
| `mkdir() "/var/lib/nginx/tmp/uwsgi" failed (13: Permission denied)` | 13 | nginx gagal **start** (bukan 500) | pastikan `/var/lib/nginx/tmp` ikut `chmod 1777` |
| `... failed (28: No space left on device)` | 28 | volume/tmpfs penuh | bersihkan staging Livewire (bagian 6) atau perbesar volume; cek `df -i` untuk inode |
| `... failed (30: Read-only file system)` | 30 | volume ter-mount `ro` | perbaiki mount Coolify/volume, redeploy |
| `... failed (2: No such file or directory)` | 2 | direktori tidak ada (induk tidak dibuat saat build) | pastikan `mkdir -p /var/lib/nginx/tmp` + daunnya ada di Dockerfile |

`[TULIS-CONTAINER]` Uji tulis nyata (file diagnostik, langsung dihapus):

```bash
docker exec -u root -i "$CTN" sh -c 't=/var/lib/nginx/tmp/client_body/.qa-tulis; touch "$t" && ls -l "$t" && rm -f "$t" && echo "TULIS_OK (uid $(id -u))" || echo "TULIS_GAGAL"'
```

Bila `TULIS_GAGAL` dengan `Permission denied` padahal container sudah berjalan image perbaikan →
berarti uid runtime bukan pemilik dan `1777` tidak terpasang; ulangi bagian 3.3 dan bandingkan
dengan `ps -o user`.

## 4. Pastikan konfigurasi benar-benar dibaca ulang `[TULIS-CONTAINER]`

`config:cache` dari build bisa membuat env baru di Coolify tidak terpakai. Cek dulu, lalu refresh.

```bash
# 4.1 apa yang sebenarnya dipakai aplikasi sekarang (endpoint vs url dibedakan, kredensial diredam)
docker exec -u www-data -i "$CTN" sh -c 'php artisan tinker --execute="
  \$d = config(\"filesystems.disks.minio\");
  foreach ([\"endpoint\",\"url\",\"bucket\",\"region\",\"key\",\"secret\"] as \$k) {
    \$v = \$d[\$k] ?? null;
    echo str_pad(\$k, 9), in_array(\$k, [\"key\",\"secret\"]) ? (\$v ? \"<set>\" : \"<kosong>\") : (\$v ?: \"<kosong>\"), PHP_EOL;
  }
  echo \"upload disk : \", config(\"filesystems.upload\"), PHP_EOL;
  echo \"app.url     : \", config(\"app.url\"), PHP_EOL;
  echo \"app.debug   : \", var_export(config(\"app.debug\"), true), PHP_EOL;
  echo \"config cache: \", (file_exists(base_path(\"bootstrap/cache/config.php\")) ? \"ADA\" : \"TIDAK ADA\"), PHP_EOL;"'
```

Bila `endpoint` ≠ `https://bedasdataapi.bandungkab.go.id` padahal `env` (bagian 1.3) sudah benar
→ cache config basi. Refresh:

```bash
docker exec -u www-data -i "$CTN" sh -c 'cd /var/www/html && php artisan config:clear && php artisan config:cache && php artisan optimize:clear --only=views 2>/dev/null; php artisan config:show app.debug 2>/dev/null || true'
```

Prefix Livewire **tidak boleh berubah** (diturunkan dari `APP_KEY`). Kalau berubah, semua HTML
ber-cache jadi rusak:

```bash
# [BACA] ambil prefix dari halaman publik, bandingkan dengan baseline 44d09c13
curl -s "$SITE/" | grep -o -E 'livewire-[0-9a-f]{8}' | sort -u
```

## 5. Sweep E2E yang wajib

Ketentuan untuk semua kasus:

- Gunakan **akun QA buang**, bukan akun nyata. Buat akun `qa.uji@example.test` (peran editor) lewat
  Kelola User, atau pakai akun QA yang sudah ada. Jangan membagikan kredensialnya ke chat.
- Semua judul/nama memakai prefix **`qa-`** supaya mudah dikenali dan dihapus.
- "Sukses di layar" **bukan** bukti. Bukti = objek ada di bucket + signed URL mengembalikan berkas
  dengan ukuran/checksum yang benar (bagian 5.7).
- Batas yang perlu diingat saat membaca hasil (semua angka dari kode, bukan asumsi):

  | Surface | Aturan server | Kompresi klien | Akibatnya |
  |---|---|---|---|
  | `/admin/galeri` (`uploadFoto`) | `image\|mimes:jpg,jpeg,png,webp\|max:10240` (10 MB) | ≤ 1 MB / 1600 px | body multipart riil ± 1 MB |
  | `/admin/berita` (`uploadGambar`) | `image\|...max:10240` (10 MB) | ≤ 1 MB / 1600 px | body ± 1 MB |
  | Gambar di dalam naskah berita (`app.js`) | — | **> 10 MB ditolak sebelum request dikirim** ("Ukuran foto artikel maksimal 10 MB…") | tidak bisa dipakai mengetes plafon PHP |
  | `/mobile/profil` (`foto_profil_baru`) | `image\|max:5120` (5 MB) | ≤ 1 MB / 1600 px | body ± 1 MB |
  | `/admin/unduhan` (`uploadBerkas`) | `file\|mimes:pdf,doc,docx,xls,xlsx,pptx,zip\|max:51200` (50 MB) | tidak ada | **body = ukuran berkas** |
  | `/admin/event` juknis (`uploadJuknis`) | `file\|mimes:pdf,doc,docx\|max:51200` (50 MB) | tidak ada | **body = ukuran berkas** |

  → Jalur gambar **tidak akan pernah** menembus plafon `post_max_size` 13 MB; plafon RC-3 hanya
  bisa dibuktikan lewat Berkas unduhan / Juknis Event. Payload JSON update Livewire juga masih
  punya plafon sendiri (`livewire.payload.max_size` bawaan paket = 1 MB).
  - Sebelum RC-3 dibereskan: unggah dokumen di atas ±13 MB **gagal** (413 untuk JSON, atau
    **HTTP 200 + halaman HTML** untuk multipart — gejala false-success).

### 5.1 U-GALERI-2MB `[TULIS-PRODUKSI]`
1. `/admin/galeri` → tab **Foto** → **Tambah Foto** (form inline).
2. Pilih berkas JPG asli **2 MB** (mis. `qa-uji-2mb.jpg`). Tunggu chip kompresi klien selesai
   ("Mengompres …" lalu hilang).
3. Isi `judul_foto` = `qa-galeri-2mb`, simpan.
4. Gagal bila: "Foto gagal diunggah. Silakan coba lagi." / spinner "Mengunggah foto…" > 60 detik.
5. Pesan validasi yang **sah** (berarti aplikasi bekerja, bukan bug transport):
   "File foto wajib diunggah.", "File harus berupa gambar.",
   "Format gambar harus jpg, jpeg, png, atau webp.", "Ukuran gambar maksimal 10 MB."
6. Sukses bila: chip pratinjau tampil **dan** setelah simpan kartu foto muncul dengan gambar benar.
   Catat `gambar_url`/path objek dari DB atau dari `src` pratinjau.

### 5.2 U-BERITA-10MB + bukti signed URL `/berkas` `[TULIS-PRODUKSI]`
1. `/admin/berita/tambah` → judul `qa-berita-10mb`, ringkasan terisi, **gambar utama ±9,5 MB**
   (JPG/PNG besar; aturan server `max:10240` KB, jadi 10,0 MB pas bisa tersenggol pembulatan).
2. Di dalam editor, sisipkan gambar dari file **`qa-berita-dalam-2mb.jpg`** (tombol upload foto
   artikel). Berkas > 10 MB **akan ditolak peramban sebelum request** dengan pesan
   "Ukuran foto artikel maksimal 10 MB…" — itu normal, bukan kegagalan server.
3. Publikasikan, lalu buka `$SITE/berita/<slug>`.
4. Gagal bila: "Gambar utama / thumbnail wajib diunggah untuk berita baru.",
   "Format gambar harus JPG, JPEG, PNG, atau WEBP.", atau gambar tidak tampil (icon rusak).
5. Sukses bila: kedua gambar tampil di halaman publik (bukan placeholder Unsplash).
6. **Bukti RC-2 paling kuat ada di sini**: naskah menyimpan `/berkas/<key>` dan rute itu menjawab
   302 ke signed URL. Cek host-nya **tanpa** menampilkan tanda tangannya:

   ```bash
   # [BACA] ambil href /berkas/... dari halaman artikel, lalu lihat Location + status akhirnya
   ARTIKEL="$SITE/berita/<slug>"
   curl -s "$ARTIKEL" | grep -o -E '/berkas/[^"'"'"' )<>]+' | sort -u | head -3
   curl -s -o /dev/null -D - "$SITE/berkas/<key-dari-atas>" \
     | grep -i '^location:' | sed -E 's#(https?://[^/]+).*#\1  <- host signed URL (query disamarkan)#'
   curl -sL -o /tmp/qa-berkas.jpg -w 'final_http=%{http_code} type=%{content_type} bytes=%{size_download}\n' \
     "$SITE/berkas/<key-dari-atas>"
   file /tmp/qa-berkas.jpg   # harus JPEG/PNG; kalau HTML berarti signed URL mengarah ke Console
   rm -f /tmp/qa-berkas.jpg
   ```

   Host `bedasdataapi.bandungkab.go.id` + `file` = JPEG → RC-2 beres.
   Host `bedasdata.bandungkab.go.id` (Console) atau `type=text/html` → RC-2 masih aktif.

### 5.3 U-UNDUHAN-10MB `[TULIS-PRODUKSI]`
1. `/admin/unduhan` → **Tambah** → judul `qa-unduhan-10mb`, kategori apa pun, berkas PDF **10 MB**.
2. Sukses bila daftar menampilkan berkas + ukuran ~10 MB, dan tombol unduh mengembalikan berkas
   dengan `Content-Length` yang sama.

### 5.4 U-UNDUHAN-50MB `[TULIS-PRODUKSI]`
1. Berkas uji: `dd if=/dev/urandom of=/tmp/qa-unduhan-50mb.zip bs=1048576 count=50`
   (ZIP/PDF diizinkan aturan `mimes:pdf,doc,docx,xls,xlsx,pptx,zip`).
2. `/admin/unduhan` → judul `qa-unduhan-50mb` → unggah → simpan.
3. Gagal dengan **RC-3 aktif** bila: HTTP 200 + halaman HTML error, atau 413 "PostTooLarge",
   atau pesan "Berkas gagal disimpan ke penyimpanan …". **Ini bukan RC-1** — RC-1 menolak di
   nginx sebelum PHP; RC-3 menolak di PHP.
4. Sukses hanya bila: baris unduhan tampil, ukuran ~50 MB, tombol unduh mengembalikan 50 MB utuh
   (checksum sama, bagian 5.7).

### 5.5 U-JUKNIS-50MB `[TULIS-PRODUKSI]`
1. `/admin/event` → pilih event → cabang → unggah **Juknis** `qa-juknis-50mb.pdf` (50 MB,
   `mimes:pdf,doc,docx|max:51200`).
2. Sukses bila `cabang_juknis_url` terisi dan tautan juknis di halaman publik/API mengembalikan
   PDF 50 MB utuh. Pesan gagal yang sah: "Ukuran juknis maksimal 50 MB." (berarti validasi
   aplikasi bekerja); pesan RC-3 = HTTP 200 + HTML / 413.

### 5.6 U-MOBILE-DAFTAR `[TULIS-PRODUKSI]` (form tanpa berkas)
1. `$SITE/mobile/daftar` → daftar akun `qa.uji2026@example.test` / nama `QA Uji Redeploy`.
2. Sukses bila flash "Pendaftaran berhasil" + redirect `/mobile/login`, dan akun terlihat di
   `/admin/pengguna` berstatus belum disetujui.
3. Lanjut `$SITE/mobile/daftar-duta` untuk jalur foto (wizard langkah 1–3), karena komponen ini
   yang memakai `wire:model` upload → `POST /livewire-<prefix>/upload-file`.
4. Nilai tambah (bukti RC-1 masih mati): submit form panjang sehingga payload update melewati
   100 KB dan pastikan tidak ada 500 nginx.

### 5.7 Bukti objek + signed URL (inti RC-2)

`[BACA]` dari browser: buka halaman yang menampilkan hasil unggah, salin `src` gambar, lalu:

```bash
# cetak HOST+path saja, query (tanda tangan) disembunyikan
printf '%s\n' "$URL_GAMBAR" | sed -E 's/\?.*$/?<parameter X-Amz ada>/'
curl -s -o /tmp/qa-bukti.img -w 'http=%{http_code} type=%{content_type} bytes=%{size_download}\n' "$URL_GAMBAR"
file /tmp/qa-bukti.img          # harus JPEG/PNG/PDF, BUKAN text/html
sha256sum /tmp/qa-bukti.img     # bandingkan dengan berkas asal
```

Gagal RC-2 bila host signed URL = `bedasdata.bandungkab.go.id` (Console) → respons HTML/403, atau
pesan S3 `The AWS Access Key Id you provided does not exist in our records` /
`S3 API Requests must be made to API port`.

`[BACA]` dari dalam container (tanpa kredensial di layar):

```bash
docker exec -u www-data -i "$CTN" sh -c 'php artisan tinker --execute="
  \$s = app(\App\Services\StorageService::class);
  echo \"disk: \", \$s->disk(), PHP_EOL;
  \$k = \"<pathobjek-dari-DB>\";
  echo \"exists: \", var_export(\Illuminate\Support\Facades\Storage::disk(\$s->disk())->exists(\$k), true), PHP_EOL;
  echo \"size: \", \Illuminate\Support\Facades\Storage::disk(\$s->disk())->size(\$k), PHP_EOL;
  \$u = \Illuminate\Support\Facades\Storage::disk(\$s->disk())->temporaryUrl(\$k, now()->addMinutes(5));
  echo \"signed host+path: \", preg_replace(\"/\?.*/\", \"?<parameter X-Amz ada>\", \$u), PHP_EOL;"'
```

`[BACA]` Census cepat semua host yang dipakai markup halaman publik setelah unggah:

```bash
for p in / /berita /galeri /unduhan /mobile/beranda; do
  printf '%-16s ' "$p"
  curl -s "$SITE$p" | grep -o -E 'https?://[a-zA-Z0-9._-]+/(berkas|storage|aplikasi-website-kormi)' \
    | sed -E 's|(https?://[^/]+).*|\1|' | sort -u | tr '\n' ' '; echo
done
```

### 5.8 Re-check RC-1 dari luar (harus tetap 419, bukan 500) `[BACA]`

```bash
PREFIX=$(curl -s "$SITE/" | grep -o -E 'livewire-[0-9a-f]{8}' | sort -u | head -1)
for n in 12288 65536 2097152 10485760; do
  head -c $((n-13)) /dev/zero | tr '\0' 'a' > /tmp/qa-pad.bin
  { printf '{"_probe":"'; cat /tmp/qa-pad.bin; printf '"}'; } > /tmp/qa-pad.json
  printf '%10s -> ' "$n"
  curl -s -o /tmp/qa-resp.html --max-time 300 -H 'Content-Type: application/json' \
    --data-binary @/tmp/qa-pad.json "$SITE/$PREFIX/update" \
    -w 'http=%{http_code} bytes=%{size_download} '
  grep -o -i '<title>[^<]*</title>' /tmp/qa-resp.html | head -1
done; rm -f /tmp/qa-pad.bin /tmp/qa-pad.json /tmp/qa-resp.html
```

Interpretasi: `419 + Page Expired` = menembus nginx (RC-1 mati). `500 + halaman nginx ±170 B`
= RC-1 aktif. `413/200-HTML` pada 10 MB = plafon PHP (RC-3), bukan RC-1.

## 6. Risiko ENOSPC: staging Livewire `[BACA]`

`config/livewire.php` menyetel `temporary_file_upload.disk = local` → berkas staged masuk ke
volume container `storage/app/private/livewire-tmp`, **bukan** ke bucket. Aturan `max:51200`
berarti satu unggah 50 MB bisa menempati puncak ~100 MB (salinan asal + salinan proses) sebelum
beres. Sampah hanya dibersihkan saat unggah **selesai** (sukses atau batal); jika proses mati di
tengah (timeout `max_execution_time`, koneksi putus), file tinggal sampai `cleanup` 24 jam.
Karena itu unggah besar berturut-turut dapat memicu errno **28** yang bentuk gejalanya mirip RC-1.

```bash
docker exec -i "$CTN" sh -c 'du -sh storage/app/private/livewire-tmp 2>/dev/null; ls -lht storage/app/private/livewire-tmp 2>/dev/null | head -12'
docker exec -i "$CTN" sh -c 'df -h storage | tail -1'
```

Bersihkan hanya file **milik uji ini** (mtime terakhir + nama dari daftar di atas), jangan
`rm -rf` direktorinya, dan jangan menyentuh file < 5 menit milik pengguna lain.

## 7. Pembersihan `[TULIS-PRODUKSI]`

1. `/admin/unduhan` → hapus `qa-unduhan-10mb`, `qa-unduhan-50mb`.
2. `/admin/event` → kosongkan juknis `qa-juknis-50mb`.
3. `/admin/galeri` → hapus `qa-galeri-2mb`; `/admin/berita` → hapus `qa-berita-10mb`.
4. `/admin/pengguna` → nonaktifkan/hapus `qa.uji@example.test` dan `qa.uji2026@example.test`.
5. Verifikasi objek ikut hilang (hapus file yatim bila ada):

   ```bash
   docker exec -u www-data -i "$CTN" sh -c 'php artisan tinker --execute="
     \$d = \Illuminate\Support\Facades\Storage::disk(config(\"filesystems.upload\"));
     foreach (\$d->files(\"qa\") as \$f) { echo \"sisa: \$f\", PHP_EOL; }
     echo \"selesai\", PHP_EOL;"'
   ```
6. Hapus file sementara lokal: `rm -f /tmp/qa-*.zip /tmp/qa-bukti.img`.
7. Catat di issue/tiket bahwa akun dan baris QA sudah dihapus (agar tidak dianggap data nyata).

## 8. Kriteria lulus

| Butir | Lulus bila |
|---|---|
| RC-1 | 5.8: semua ukuran s.d. 10 MB → 419 (Laravel), tidak ada 500 nginx; 3.3 `1777` pada daun spool; 3.4 tidak ada errno 13 |
| RC-2 | 4.1 `endpoint = https://bedasdataapi.bandungkab.go.id`; 5.7 signed URL host = API host dan GET mengembalikan gambar nyata (`file` = JPEG/PNG), bukan HTML |
| RC-3 | `sed` bagian 2 menampilkan `post_max_size = 64M` (JANGAN pakai `php -r` — CLI membaca `conf.d` 100M, bukan `.user.ini`); ambang HTTP bagian `[UJI-BUKTI]`: body 60.000.000 → 419 dan 68.000.000 → 413 ber-`Set-Cookie`; U-UNDUHAN-50MB + U-JUKNIS-50MB berhasil utuh (checksum sama) |
| UI tidak False-Success | 5.4: kegagalan > plafon menampilkan pesan Indonesia, **dan** respons transport bukan `HTTP 200 + text/html` |
| Kebersihan | 3.4/6: tidak ada errno 28; `livewire-tmp` kembali ~0 setelah pembersihan |
| Debug off | 4.1 `app.debug = false`; `POST /livewire-<prefix>/js/x.js` → halaman error minimal, bukan ±260 KB stack trace |

## 9. Log hasil (isi saat menjalankan)

| Kasus | Waktu | Ukuran nyata di kabel | HTTP | Host signed URL | Bukti objek | Catatan |
|---|---|---|---|---|---|---|
| U-GALERI-2MB | | | | | | |
| U-BERITA-10MB | | | | | | |
| U-UNDUHAN-10MB | | | | | | |
| U-UNDUHAN-50MB | | | | | | |
| U-JUKNIS-50MB | | | | | | |
| U-MOBILE-DAFTAR | | | | | | |
| RC-1 re-check (5.8) | | | | | | |
