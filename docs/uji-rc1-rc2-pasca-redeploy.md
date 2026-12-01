# Uji Pasca-Redeploy — RC-1 (nginx spool), RC-2 (endpoint MinIO), RC-3 (plafon PHP)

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

> **[LABEL]** Tabel di bawah ini baseline **SEBELUM** RC-1 (spool nginx) dan RC-3 (plafon PHP)
> ter-deploy. Ukuran ulang setelah keduanya terpasang ada di **§0.7**: RC-1 dan RC-3 terbukti
> **sudah tidak aktif** di produksi, jadi langkah §3 dan §2 berubah status dari "perbaiki" menjadi
> "konfirmasi saja".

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

### 0.7 Ukuran ulang setelah RC-1 + RC-3 ter-deploy (2026-12-02 ~19:44–19:50 UTC, Project manager)

Metode: `curl --data-binary @file` dan `-F` terhadap endpoint Livewire produksi, tanpa login,
tanpa kredensial, tanpa menulis objek bucket.

| Ukuran body | Content-Type | Status | Yang membalas |
|---|---|---|---|
| 13.700.000 B | multipart | **419** | Laravel (`Page Expired`) — ambang lama 13.631.488 B **hilang** |
| 20.000.000 B | multipart | **419** | Laravel |
| 52.428.800 B (tepat 50 MiB) | multipart | **419**, body 6.609 B `Page Expired`, `set-cookie: laravel_session` ada | Laravel (RC-3 tercapai: request sampai ke aplikasi) |
| 66.000.000 B | urlencoded | **419** normal | Laravel |
| 67.200.000 B | urlencoded | **HTTP 200** + body 153 B `Fatal error: Allowed memory size of 268435456 bytes exhausted (tried to allocate 67203072 bytes)` | PHP langsung (tanpa `cache-control: no-cache, private`) |
| 105.000.000 B | urlencoded | **413** body 176 B `<title>413 Request Entity Too Large</title>` | nginx (`client_max_body_size 100M`) |
| — | `POST /livewire-44d09c13/js/nope.js` | **405** body **258.897 B**, 32 frame `vendor/` | Laravel dengan `APP_DEBUG` masih **true** |

Kesimpulan ukuran ulang:

1. **RC-1 sudah tidak aktif.** Tidak ada satu pun ukuran yang menghasilkan halaman error nginx
   (500/170 B) lagi; body besar menembus nginx sampai ambang 100M-nya.
2. **RC-3 sudah tidak aktif untuk multipart.** Gerbang pindah dari 13.631.488 B ke ~67,1 MB
   (= 64 × 1048576), persis `post_max_size = 64M` pada `public/.user.ini`. Aturan menu 50 MB
   sekarang benar-benar sampai ke validator.
3. **Temuan baru: tebing body non-multipart.** urlencoded/JSON di-parse PHP **di dalam memori**,
   jadi sebelum `ValidatePostSize` sempat membalas 413, `memory_limit` 256M habis dan fatal-nya
   dikirim ke klien sebagai **HTTP 200** + 153 B. Ini bukan "aplikasi menolak dengan cara salah":
   worker PHP mati saat membaca body, jadi Laravel tidak pernah ikut menjawab. Harness §2.2
   menunjukkan penyebabnya — pada fase baca-body yang dipakai adalah `post_max_size` **global**
   (conf.d 100M), bukan 64M dari `public/.user.ini`, dan memori habis pada ±1/4 `memory_limit`.
   Obat yang dipasang: `display_errors = 0` + `log_errors = 1` di `public/.user.ini` (§2, §2.2) —
   menutup bocoran `memory_limit` + path absolut, tapi balasannya menjadi 502 nginx.
4. **`APP_DEBUG` masih true** di produksi (baris 405 di atas) dan itu tidak bisa ditutup dari
   `public/.user.ini` — nilainya datang dari environment Coolify.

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

## 2. RC-3 — plafon PHP (sudah terpasang; bagian ini sekarang untuk konfirmasi) `[BACA]`

`public/.user.ini` (ter-commit) menimpa `conf.d/custom.ini` karena PHP-FPM memakai `.user.ini`
per direktori, dan skrip yang dieksekusi ada di `public/`.

- Opsi A (DISSETUJUI, sudah dikerjakan RC-3): `public/.user.ini` berisi
  `upload_max_filesize = 60M`, `post_max_size = 64M`, `memory_limit = 256M`,
  `max_execution_time = 300`, `max_input_time = 300`, **`display_errors = 0`**, **`log_errors = 1`**.
  Angka 64M (bukan 65M) adalah keputusan manajer proyek; yang penting rantai tetap naik:
  50 MB < 60 MB < 64 MB < 100 MB (`client_max_body_size`). Regresi dijaga
  `tests/Unit/PlafonTransportPhpUnggahanTest.php` (sumber angkanya dibaca dari `app/**`,
  `routes/**`, `config/livewire.php`, `docker/nginx.conf`, `Dockerfile`).
- Opsi B (DITOLAK): hapus `public/.user.ini` sehingga `conf.d` (100M) berlaku. Tidak dipilih karena
  `conf.d` tidak dipakai jalur non-Docker dan kehilangan jendela penolakan sisi aplikasi.

`[BACA]` Konfirmasi isi file yang terpasang di container:

```bash
docker exec -i "$CTN" sh -c 'sed -n "/^;/d;/^$/d;p" /var/www/html/public/.user.ini'
# harapan tepat: 60M / 64M / 256M / 300 / 300 / 0 / 1
docker exec -i "$CTN" sh -c 'ls -l /var/www/html/public/.user.ini'
# JANGAN mengonfirmasi plafon dengan php -r / php -i dari docker exec: itu SAPI cli, yang hanya
# melihat conf.d/custom.ini (100M) dan tidak pernah membaca .user.ini. Lihat perangkap no. 1.
```

`[!]` Perangkap yang sudah terbukti membuat uji salah simpul:

1. **CLI tidak membaca `.user.ini`.** `php -r` dan `php artisan ...` berjalan pada SAPI `cli`;
   `php artisan serve` memakai SAPI `cli-server`; **Laravel Herd** juga tidak membacanya (nginx Herd
   mengirim `SCRIPT_FILENAME` ke `server.php` bawaannya sendiri). Terukur: CLI host memberi
   `2M | 8M` dan `display_errors` bawaan, walaupun file ini ada. Jadi nilai dari CLI **bukan** bukti
   plafon FPM — QA lokal bisa false-PASS sekaligus false-FAIL. Bukti plafon hanya sah dari request
   HTTP di container produksi (atau php-fpm yang menyorot direktori `public/`).
2. **`user_ini.cache_ttl` = 300 detik.** Worker FPM menyimpan hasil parse file lama sampai TTL lewat
   atau pool di-reload. Kalau hasil uji pertama masih angka lama, tunggu 5 menit / restart container
   sebelum menyimpulkan.

`[UJI-BUKTI]` Pembeda ambang transport lewat HTTP, tanpa login dan tanpa menulis objek. Endpointnya
**`POST $SITE/$PREFIX/update`** (bukan `/backend/login` — rute itu tidak ada; prefix admin adalah
`/admin`, lihat §5.8):

```bash
PREFIX=$(curl -s "$SITE/" | grep -o -E 'livewire-[0-9a-f]{8}' | sort -u | head -1)
test -n "$PREFIX" || { echo "prefix Livewire tidak ditemukan"; exit 1; }

# PENTING: tulis file dulu. --data-binary "$(...)" TIDAK akan jalan: satu argumen
# execve dibatasi MAX_ARG_STRLEN Linux = 131072 byte (getconf ARG_MAX di host uji
# saya = 1048576, dan itu batas total environ+argv, bukan batas satu argumen).
# Argumen puluhan megabyte membuat curl tidak dieksekusi sama sekali (E2BIG dari
# shell), jadi uji versi lama menghasilkan "tidak ada output" — bukan 413/419.
head -c 60000000 /dev/zero | tr '\0' 'a' > /tmp/qa-pad.bin   # 60 MB
ls -l /tmp/qa-pad.bin                                        # gate: harus 60000000

for N in 20 60 67 105; do
  head -c $((N * 1000000)) /dev/zero | tr '\0' 'a' > /tmp/qa-pad-$N.bin
  printf '%4d MB -> ' "$N"
  curl -s -o /tmp/b-$N.html -D /tmp/h-$N.txt -X POST "$SITE/$PREFIX/update" \
    --data-binary "@/tmp/qa-pad-$N.bin" \
    -H 'Content-Type: application/x-www-form-urlencoded' -w '%{http_code} %{content_type} %{size_download}\n'
done
rm -f /tmp/qa-pad*.bin /tmp/b-*.html /tmp/h-*.txt
```

Diferensiasi **berdasarkan body, bukan header cookie**. `ValidatePostSize` adalah middleware global
(`Illuminate/Foundation/Configuration/Middleware.php:459`) sehingga `StartSession` dan
`AddQueuedCookiesToResponse` (grup `web`, baris 486-487) **belum berjalan** saat ia melempar —
413 buatan Laravel juga **tidak** membawa `Set-Cookie`. Pembeda yang benar:

| Yang membalas | Ciri body |
|---|---|
| nginx (`client_max_body_size 100M`) | ±170-176 B, `<title>413 Request Entity Too Large</title>`, ada `<center>nginx</center>` |
| Laravel (`PostTooLargeException`) | halaman error aplikasi (ribuan byte, `Symfony/Laravel`, bukan template nginx) |
| PHP langsung (tebing memori urlencoded) | **HTTP 200** + ±153 B `Fatal error: Allowed memory size ... exhausted`, TANPA `cache-control: no-cache, private` |

Yang diharapkan setelah RC-3 + `display_errors = 0`:

- `20 MB` dan `60 MB` → **419** halaman `Page Expired` Laravel (body lolos transport).
- `105 MB` → **413** halaman nginx.
- `67 MB` urlencoded → **tidak lagi** membocorkan teks `Fatal error`. Hasil terukur harness (§2.2):
  status berubah menjadi **HTTP 502 halaman nginx** (bukan 200), body tanpa `Allowed memory size`
  dan tanpa path absolut; pesannya pindah ke log stderr FPM → `docker logs "$CTN"`.
- Untuk multipart, `68.000.000` B seharusnya **413 halaman Laravel** (ambang 64 × 1048576 =
  67.108.864 B). Catatan: pada urlencoded di produksi 413 Laravel bahkan tidak muncul — yang muncul
  HTTP 200 + fatal memori (butir ke-3), karena PHP kehabisan `memory_limit` lebih dulu.
- Sebelum RC-3, ambang 413 aplikasi ada di 13.631.488 B (terukur).

Bukti `display_errors` **sudah dikerjakan di harness lokal** (§2.2), jadi §2 tidak lagi menyuruh
mengulanginya di container. Yang tersisa untuk produksi cuma konfirmasi satu baris: body urlencoded
kebesaran tidak lagi memuat teks `Fatal error` dan pesannya muncul di `docker logs "$CTN"`.

Catatan tambahan yang harus dibaca sebelum menyalahkan `.user.ini`: `max_execution_time` pada Linux
adalah **waktu CPU** (`setitimer(ITIMER_PROF)`, `Zend/zend_execute_API.c` PHP-8.2:1559-1566), bukan
wall-clock; pemotong wall-clock di stack ini `fastcgi_read_timeout 300` (`docker/nginx.conf:115`).
Unggahan lambat juga tidak dipotong `max_input_time` karena nginx men-buffer body penuh lebih dulu
(`fastcgi_request_buffering` default on).

## 2.1 Tebing unggah multi-berkas (dokumentasi, belum ada keputusan)

Livewire v4 mengumpulkan **semua** berkas satu properti dalam **satu** POST
(`vendor/livewire/livewire/dist/livewire.js:751` `uploadMultiple` → `:776` `handleSignedUrl`,
`formData.append("files[]", file)` per berkas). Artinya `post_max_size = 64M` adalah plafon
**agregat**, bukan per berkas. Contoh nyata: Galeri `uploadBulkFoto.*` `max:10240` tanpa batas jumlah
(`app/Livewire/Backend/Galeri/GaleriKelola.php:92` dan `:105`) → 7 berkas 10 MB ≈ 73,4 MB body sudah
melewati `upload_max_filesize` dan dijawab 413 walau tiap berkas sendiri sah. Komponen Galeri
**sengaja tidak diubah**; batas jumlah berkas diputuskan kemudian. Uji: **U-GALERI-BULK-7X10MB** (§5.9).

## 2.2 Bukti harness lokal untuk `display_errors` dan tebing urlencoded (sudah dikerjakan)

Tidak perlu diulang di container. Harness: `php-fpm 8.2.29` (Homebrew, SAPI fpm — **bukan**
cli-server) + `nginx 1.31.10`, root direktori berisi `index.php` yang memetakan `ini_get()` dan
`.user.ini` persis pola produksi. Pool FPM menyetel `php_value[post_max_size] = 100M` dan
`php_value[memory_limit] = 48M` (analog `Dockerfile:85-90` conf.d/custom.ini), `.user.ini`
`upload_max_filesize = 60M`, `post_max_size = 64M`, `log_errors = 1`. FPM di-restart tiap seri
supaya `user_ini.cache_ttl` 300 detik tidak ikut bermain. Request dibangun di memori (tanpa file
besar di disk), content-type urlencoded satu parameter raksasa dan multipart satu berkas.

| Kondisi | Hasil terukur |
|---|---|
| GET kecil (konfirmasi `.user.ini` terbaca FPM) | `post_max_size=64M memory_limit=... display_errors=...` = nilai file, **bukan** nilai pool |
| `display_errors = 1`, urlencoded 45.000.008 B | **HTTP 200**, body **152 B** `Fatal error: Allowed memory size of 50331648 bytes exhausted (tried to allocate 45999993 bytes) in Unknown on line 0` — signature identik dengan produksi (153 B) |
| `display_errors = 0`, body sama | **HTTP 502** halaman nginx (±158 B), **tidak ada** teks fatal di response; pesan yang sama tetap tertulis di log stderr FPM |
| Uji urutan: pool `php_value[display_errors]=0` + `.user.ini = 1` | fatal **tetap bocor** → file per-direktori yang memutuskan, dan ia **sudah aktif** saat fatal dirender |
| multipart 70.000.000 B (`.user.ini` 64M, pool 100M) | ditolak PHP: `POST Content-Length of 70000128 bytes exceeds the limit of 67108864 bytes` → ambalnya **nilai `.user.ini`** |
| urlencoded 70.000.000 B (satu worker, setelah GET dump) | **tidak ditolak**, body di-parse → fatal memori → ambalnya **nilai pool/conf.d**, bukan `.user.ini` |
| urlencoded 30.000.000 B dengan `.user.ini` 20M, pool 100M | tetap di-parse (bukti pengulangan baris sebelumnya) |
| multipart 30.000.000 B dengan `.user.ini` 20M | ditolak pada ambal `20971520` |
| urlencoded 105.000.000 B | **HTTP 413** dari nginx `client_max_body_size 100M`, tanpa pesan PHP |
| ambang memori, `memory_limit = 48M` | 11.000.000 B lolos; 12.000.000 B fatal → amplifikasi **4,2–4,6×**; produksi 66 MB lolos / 67,2 MB fatal pada 256M → **4,0×** |

Tiga kesimpulan yang mengubah cara membaca runbook:

1. **`display_errors = 0` benar-benar menutup kebocoran** (butir 2), tapi hasilnya **502 nginx**,
   bukan 413 berpesan Indonesia. Klien tidak tahu apa yang salah; operator harus melihat
   `docker logs`.
2. **`post_max_size` di `.user.ini` tidak menjadi gerbang body non-multipart.** Yang berlaku pada
   fase baca-body adalah nilai global (`Dockerfile:87` conf.d `post_max_size = 100M`), jadi tebing
   urlencoded/JSON ditentukan oleh `memory_limit` (~1/4-nya) dan `client_max_body_size` nginx.
   Kalau ingin 413 rapi untuk jalur itu, nilai conf.d yang harus ≤ 64M — **di luar izin tugas ini**
   (`Dockerfile` tidak boleh disentuh), jadi keputusan untuk Project manager.
3. Body non-multipart yang aman dengan `memory_limit = 256M` adalah **± 60 MB** (256/4,2); di atas
   itu request mati di tengah jalan apa pun isi `public/.user.ini`. Catatan: transport update
   Livewire adalah **JSON** (`vendor/livewire/livewire/dist/livewire.js:6338-6341`,
   `body: JSON.stringify(...)`, `Content-type: application/json`), jadi jalur ini nyata — tapi
   angka tebing untuk JSON **belum saya ukur** (yang terukur hanya urlencoded), dan fatal JSON
   terjadi di dalam skrip sehingga balasannya kemungkinan 500/`error_internal`, bukan 502. Uji
   lanjutan: `POST $SITE/$PREFIX/update` dengan `Content-type: application/json` dan body
   `{"digest":"","payload":"<60 MB>"} `→ catat status + apakah teks fatal bocor.

Harness sudah dihancurkan (`/tmp/harness-r9` dihapus, tidak ada berkas besar tertinggal).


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
1. **Fixture harus berkas SAH, bukan random bytes.** `dd if=/dev/urandom` diberi nama `.pdf`/`.zip`
   tetap ditolak validator `mimes:` lebih dulu (Laravel melakukan sniffing → `application/octet-stream`),
   jadi uji 50 MB Anda tidak pernah menguji transport sama sekali. Resep yang sudah diverifikasi:

   ```bash
   f=/tmp/qa-unduhan-50mb.zip
   printf 'PK\x03\x04' > "$f"
   head -c 52428792 /dev/zero | tr '\0' 'x' >> "$f"
   printf 'PK\x05\x06' >> "$f"
   ls -l "$f" | awk '{print "ukuran:", $5}'   # gate: WAJIB 52428800
   file "$f"                                  # gate: "Zip archive data ...", BUKAN "data"
   ```

   Versi PDF (untuk `mimes:pdf` di 5.5):

   ```bash
   g=/tmp/qa-juknis-50mb.pdf
   printf '%%PDF-1.4\n' > "$g"
   head -c 52428785 /dev/zero | tr '\0' '0' >> "$g"
   printf '\n%%EOF\n' >> "$g"
   ls -l "$g" | awk '{print "ukuran:", $5}'   # gate: WAJIB 52428800
   file "$g"                                   # gate: "PDF document, version 1.4"
   ```

   Kedua resep di atas **saya jalankan dan ukur** (2026-12-02, host): keduanya menghasilkan
   `52428800` byte persis, `file` melaporkan `PDF document, version 1.4` / `Zip archive data`,
   dan `finfo(FILEINFO_MIME_TYPE)` = `application/pdf` / `application/zip` → lolos `mimes:`
   maupun `max:51200`. Angka padding sebelumnya (52428796 dan 52428791) menghasilkan
   **52.428.804 B** dan **52.428.806 B**: lebih besar dari `max:51200` (52.428.800 B), jadi
   uji 50 MB akan langsung dijawab "maksimal 50 MB" dan disalah-artikan sebagai RC-3 aktif.
   Gate `ls -l` di atas ada supaya kesalahan itu tidak bisa lolos diam-diam.

   `52428800 B = 50 MiB` persis, sama dengan aturan `max:51200` (KB). Kalau `file` masih bilang
   "data", fixture-nya salah — perbaiki dulu, jangan lanjut.
2. `/admin/unduhan` → judul `qa-unduhan-50mb` → unggah → simpan.
3. Gagal dengan **RC-3 aktif** bila: HTTP 200 + halaman HTML error, atau 413 "PostTooLarge",
   atau pesan "Berkas gagal disimpan ke penyimpanan …". **Ini bukan RC-1** — RC-1 menolak di
   nginx sebelum PHP; RC-3 menolak di PHP. (Terukur 2026-12-02: multipart 52.428.800 B sudah
   **lolos** transport dan dijawab 419/validator, jadi kedua RC sudah mati.)
4. Sukses hanya bila: baris unduhan tampil, ukuran ~50 MB, tombol unduh mengembalikan 50 MB utuh
   (checksum sama, bagian 5.7).

### 5.5 U-JUKNIS-50MB `[TULIS-PRODUKSI]`
1. `/admin/event` → pilih event → cabang → unggah **Juknis** `qa-juknis-50mb.pdf` (50 MiB,
   **PDF sah** dari resep 5.4, jangan `/dev/urandom`), `mimes:pdf,doc,docx|max:51200`.
2. Sukses bila `cabang_juknis_url` terisi dan tautan juknis di halaman publik/API mengembalikan
   PDF 50 MB utuh. Pesan gagal yang sah: "Ukuran juknis maksimal 50 MB." (berarti validasi
   aplikasi bekerja); pesan RC-3 = HTTP 200 + HTML / 413.

### 5.9 U-GALERI-BULK-7X10MB `[TULIS-PRODUKSI]` (tebing agregat, BUKAN kegagalan RC-1/RC-3)

Livewire mengirim seluruh berkas satu properti dalam SATU POST, jadi tujuh berkas 10 MB
(≈ 73,4 MB body) melewati `post_max_size = 64M` walau tiap berkas sah menurut `max:10240`
lihat §2.1.

1. `/admin/galeri` → pilih album → unggah massal **7 berkas JPG/PNG @ ±10 MB** dengan nama
   `qa-galeri-10mb-1.jpg` … `qa-galeri-10mb-7.jpg`. Pakai JPEG nyata (mis. `convert -resize 4000x3000`
   dari aset yang ada lalu atur kualitas sampai ±10 MB) supaya `image|mimes:` lolos; random bytes
   akan ditolak sebelum transport, sama seperti kesalahan fixture di 5.4.
2. Catat apa yang muncul: **pesan Indonesia** tentang ukuran = perilaku benar; **413 mentah nginx**
   atau layar "sukses" tanpa foto = cacat yang sedang dicari.
3. Ini uji **informasional**: hasilnya menjadi masukan keputusan "batas jumlah berkas per batch",
   bukan syarat lulus RC-3. Bila ingin unggahan 7x10 MB berhasil, jalur yang tersedia adalah memilih
   ≤ 6 berkas (≈ 60 MB) — sampai keputusan batch diambil.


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
5. Verifikasi objek ikut hilang. **Jangan** memakai `$d->files("qa")`: key objek selalu
   `folder/uuid.ext` (`app/Services/StorageService.php:204` untuk gambar, `:239` untuk SVG,
   `:470` untuk berkas), jadi tidak pernah ada prefix `qa/` dan loop itu **selalu kosong**
   — lulus tanpa membuktikan apa pun. Yang benar: catat key tiap entri QA saat membuat barisnya
   (kolom "Bukti objek" di §9), lalu uji per key + sensus folder nyata:

   ```bash
   # Ganti daftar ini dengan key persis dari DB (folder/uuid.ext), bukan nama qa-...
   docker exec -u www-data -i "$CTN" sh -c 'php artisan tinker --execute="
     \$d = \Illuminate\Support\Facades\Storage::disk(config(\"filesystems.upload\"));
     foreach ([\"<key-qa-berita-10mb>\", \"<key-qa-unduhan-50mb>\", \"<key-qa-juknis-50mb>\", \"<key-qa-galeri-2mb>\"] as \$k) {
       echo str_pad(\$k, 46), \" masih ada: \", var_export(\$d->exists(\$k), true), PHP_EOL;
     }
     foreach ([\"unduhan\", \"berita\", \"galeri\", \"galeri/foto\", \"dokumen\", \"gambar\"] as \$f) {
       echo str_pad(\$f, 14), \" jumlah objek: \", count(\$d->allFiles(\$f)), PHP_EOL;
     }"'
   ```

   Lulus = semua key QA `masih ada: false`. Sensus folder hanya untuk melihat tidak ada angka
   yang melonjak setelah uji; selisih dengan baseline dicatat, tidak otomatis dianggap sampah.
   File yatim yang benar-benar ingin dihapus disebut namanya satu per satu — jangan hapus
   per-folder.
6. Hapus file sementara lokal: `rm -f /tmp/qa-*.zip /tmp/qa-*.pdf /tmp/qa-*.jpg /tmp/qa-pad*.bin /tmp/qa-pad*.json /tmp/qa-resp.html /tmp/qa-bukti.img /tmp/b-*.html /tmp/h-*.txt`.
7. Catat di issue/tiket bahwa akun dan baris QA sudah dihapus (agar tidak dianggap data nyata).

## 8. Kriteria lulus

Status per 2026-12-02 ~19:50 UTC: **RC-1 dan RC-3 sudah terukur tidak aktif di produksi**
(§0.7), jadi butir keduanya turun menjadi "konfirmasi", dan tebing urlencoded menjadi butir baru
yang harus dibuktikan setelah `display_errors = 0` ikut ter-deploy.

| Butir | Lulus bila |
|---|---|
| RC-1 | 5.8: semua ukuran s.d. 10 MB → 419 (Laravel), tidak ada 500 nginx; 3.3 `1777` pada daun spool; 3.4 tidak ada errno 13 |
| RC-2 | 4.1 `endpoint = https://bedasdataapi.bandungkab.go.id`; 5.7 signed URL host = API host dan GET mengembalikan gambar nyata (`file` = JPEG/PNG), bukan HTML |
| RC-3 (plafon) | `sed` §2 menampilkan `post_max_size = 64M` **dan** `display_errors = 0` (JANGAN pakai `php -r`/`php -i` dari `docker exec`: SAPI cli tidak membaca `.user.ini`); **multipart 52.428.800 B → 419** (bukan 413); **urlencoded 60.000.000 B → 419**; **105.000.000 B → 413 halaman nginx** (body ±176 B `<title>413 Request Entity Too Large</title>`); U-UNDUHAN-50MB + U-JUKNIS-50MB berhasil utuh memakai **PDF/ZIP sah** (resep 5.4) dan checksum sama |
| Tebing urlencoded | 67–68 MB urlencoded **tidak lagi** menampilkan teks `Fatal error: Allowed memory size ...` maupun path absolut (sebelum `display_errors = 0` terukur di produksi: HTTP 200 + 153 B fatal). Yang terukur di harness §2.2 sesudahnya: **HTTP 502 halaman nginx** tanpa teks fatal + pesan tetap di `docker logs "$CTN"` — jadi kode status 502 **diterima**, yang wajib hilang hanya bocorannya |
| UI tidak False-Success | 5.4: kegagalan > plafon menampilkan pesan Indonesia, **dan** respons transport bukan `HTTP 200 + text/html` |
| Kebersihan | 3.4/6: tidak ada errno 28; `livewire-tmp` kembali ~0 setelah pembersihan; §7 butir 5: semua key QA `exists = false` |
| Debug off | 4.1 `app.debug = false`; `POST /livewire-<prefix>/js/x.js` → halaman error minimal, bukan ±260 KB stack trace (terukur masih 258.897 B → **butir ini belum lulus**) |
| Informasi (bukan lulus/gagal) | 5.9 U-GALERI-BULK-7X10MB: hasilnya dicatat sebagai masukan keputusan batas jumlah berkas per batch |
| Keputusan (bukan lulus/gagal) | §2.2 butir 2: `post_max_size` **global** di `Dockerfile:87` (conf.d/custom.ini, 100M) yang memotong body urlencoded/JSON, bukan `public/.user.ini`. Menurunkannya ke ≤ 64M membuat jalur itu membalas 413 rapi sebagai ganti 502. Menubah `Dockerfile` di luar izin tugas RC-3 → menunggu keputusan Project manager |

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
| RC-3 ambang (§2 `[UJI-BUKTI]`) | | | | | | |
| Tebing urlencoded 67–68 MB | | | | | | |
| U-GALERI-BULK-7X10MB (5.9) | | | | | | |
| Debug off (`/js/x.js` → 405) | | | | | | |

Kolom **Bukti objek** wajib diisi KEY objek persis dari DB (`folder/uuid.ext`, contoh
`unduhan/8f1c….pdf`), bukan nama `qa-…`: §7 butir 5 menguji `exists()` per key itu. Tanpa key,
verifikasi pembersihan tidak bisa dijalankan.
