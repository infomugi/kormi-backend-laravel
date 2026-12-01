# Uji Produksi kormibdg.id — Register, Upload, Login (1 Desember 2026)

Ruang lingkup: verifikasi fungsional lewat browser nyata (Qoder in-app browser, Chromium) pada
`https://kormibdg.id/mobile/*`. Build pembanding: checkout lokal `aad12fc` dengan situs dev
`https://kormi-backend-laravel.test`.

Catatan permukaan uji: panel Browser tidak terlihat (viewport terlampir 0×0), maka interaksi
didokumentasikan lewat state DOM + network + console, bukan screenshot. Klik/isi memakai
peristiwa DOM asli pada komponen Livewire (`wire:model` / `wire:submit`), dan berkas dimasukkan
ke `<input type=file>` sungguhan sehingga pipeline kompresi klien ikut terpakai.

## Hasil

| # | Uji | Permukaan | Hasil |
|---|-----|-----------|-------|
| R1 | Submit form daftar kosong | prod `/mobile/daftar` | PASS (dengan catatan) — validasi HTML5 `required` memblokir sebelum request; pesan peramban berbahasa Inggris |
| R2 | Validasi sisi server (nama <3, telepon <9, sandi tidak cocok, tanpa persetujuan) | prod `/mobile/daftar` | PASS — 4 pesan Indonesia muncul |
| R3 | Registrasi akun baru | prod `/mobile/daftar` | PASS — flash "Pendaftaran berhasil! … menunggu persetujuan …" + redirect `/mobile/login` |
| R4 | Email duplikat | prod `/mobile/daftar` | PASS — "Alamat email sudah terdaftar…" (baris R3 terbukti tersimpan) |
| L1 | Login akun belum disetujui | prod `/mobile/login` | PASS — "Akun Anda belum disetujui oleh Administrator KORMI…" |
| L2 | Login email tak terdaftar | prod `/mobile/login` | PASS — "Alamat email tidak terdaftar dalam sistem CMS KORMI." |
| L3 | Login sukses (akun QA setelah disetujui admin) | prod → `/mobile/dashboard` | PASS — redirect per peran benar |
| L4 | Logout | prod `/mobile/profil` | PASS — ke `/login`; `/mobile/dashboard` setelah logout diarahkan ke login |
| U1 | Kompresi klien JPG 5,5 MB / 3000×6492 | prod `/mobile/daftar-duta` | PASS (kompresi) → 111.273 B di `<input>`; chip "Mengompres foto…" muncul |
| U2 | Unggah Livewire berkas 116 KB | prod `/mobile/daftar-duta`, `/mobile/profil` | **FAIL** — `POST /livewire-44d09c13/upload-file` tidak pernah selesai, UI macet "Mengunggah foto…" >60 s |
| U3 | Unggah berkas 4,7 KB (< ambang) | prod `/mobile/profil` | PASS — upload-file 200 + pratinjau muncul |
| U4 | Simpan profil dengan foto terunggah | prod `/mobile/profil` | **FAIL** — "Data tersimpan, tetapi foto profil gagal diunggah." (persist ke object storage gagal) |
| U5 | Konversi HEIC → JPEG | dev `/mobile/profil` | PASS — 220.466 B HEIC jadi `foto-iphone.jpg` 111.844 B; objek tersimpan FFD8FF, 739×1600 |
| U6 | Alur upload lengkap (kompresi → temp → MinIO → tampilan) | dev | PASS — objek `pengguna/profil/<uuid>.jpg` 111.273 B, 739×1600; objek lama terhapus otomatis |
| U7 |Wizard duta langkah 1–3 (dropdown kecamatan/desa dependen) | prod | PASS — validasi langkah + data wilayah nyata termuat |
| X1 | Regression suite Laravel (phpunit) | lokal | **NOT RUN** (dialihkan: bukti end-to-end sudah diambil pada dua lingkungan) |

Kesimpulan sementara: **logika aplikasi register/login benar**, baik di produksi maupun dev.
**Fitur upload mati total di produksi** karena dua sebab terpisah; di dev alur yang sama lolos penuh.

## Temuan kritis 1 — nginx produksi menolak body POST > ±8 KB (HTTP 500)

Ambang terukur pada `POST /livewire-44d09c13/upload-file`:

| ukuran body | hasil |
|---|---|
| 68 B – 8 KB | 419 (masuk Laravel) |
| 12 KB | 500 (halaman error nginx, `content-length: 170`, tanpa header Laravel) |
| 16 KB, 24 KB, 32 KB, 64 KB, 96 KB | 500 |
| 5,5 MB | 500, koneksi ditutup setelah ±130 KB (`size_upload=130782` = 128 KiB) |

`POST /livewire-44d09c13/update` dengan body JSON 30 KB juga 500 → **bukan khusus rute upload**:
setiap request Livewire yang snapshot-nya melebihi buffer (form teks panjang, editor berita,
angket berfoto) ikut gagal.

Penyebab yang paling mungkin: `client_body_buffer_size` default (8k) dilampaui → nginx menuliskan
body ke `client_body_temp_path`, dan penulisan itu gagal (permission/ownership/dir hilang/disk penuh).
Bukan `client_max_body_size` (kalau itu, kodenya 413, bukan 500).

Gejala di UI: XHR upload tidak pernah menerima respons (status `undefined`), indikator
"Mengunggah foto…" tinggal selamanya, tanpa pesan error — pengguna tidak diberi tahu apa pun.

### Langkah perbaikan di server (jalankan sebagai root/deploy user di kormibdg.id)

```bash
# 1. Lihat sebab nginx gagal
sudo tail -n 200 /var/log/nginx/error.log | grep -iE "client body|temporary file|no space|permission denied|mkdir"

# 2. Temukan path & ownership direktori body
nginx -V 2>&1 | tr ' ' '\n' | grep -iE "body-temp-path|http-temp-path"
ls -ld /var/lib/nginx/body /var/cache/nginx/client_temp 2>/dev/null   # sesuaikan hasil langkah 2
stat -c '%U:%G %a' /var/lib/nginx/body 2>/dev/null
grep -E "^[[:space:]]*user" /etc/nginx/nginx.conf

# 3. Ruang disk & inode (disk penuh juga memberi 500 jenis ini)
df -h /var /tmp ; df -i /var /tmp

# 4. Perbaiki kepemilikan/izin lalu reload
sudo mkdir -p /var/lib/nginx/body
sudo chown -R nginx:nginx /var/lib/nginx   # pakai user worker dari langkah 2 bila berbeda
sudo chmod 700 /var/lib/nginx/body
sudo nginx -t && sudo systemctl reload nginx

# 5. (opsional) kurangi spooling disk untuk body menengah
#    di http/server block: client_body_buffer_size 256k;  client_max_body_size 12m;

# 6. Uji ulang tanpa login (harus 419, bukan 500)
head -c 200000 /dev/zero | tr '\0' 'A' > /tmp/probe.jpg
curl -s -o /dev/null -w "%{http_code}\n" -X POST \
  "https://kormibdg.id/livewire-44d09c13/upload-file?expires=1&signature=x" -F "file=@/tmp/probe.jpg"
rm -f /tmp/probe.jpg
```

Bila nginx berada di belakang CDN/proxy (mis. Cloudflare), ulangi langkah 1–3 pada komponen proxy
dan pastikan batas unggah proxy tidak lebih kecil dari 12 MB.

## Temuan kritis 2 — persist ke object storage gagal di produksi

Dengan berkas 4,7 KB (lolos nginx) unggahan sementara sukses (200 + pratinjau), tetapi "Simpan
Perubahan" menghasilkan:

- flash: `Data tersimpan, tetapi foto profil gagal diunggah.`
- error field: `Foto gagal diunggah. Silakan coba lagi.`

Pesan itu berasal dari cabang `catch (\Throwable)` (`app/Livewire/Mobile/Profil.php` ± baris 199),
bukan `InvalidArgumentException` (± baris 196) → jadi ini kegagalan penyimpanan, bukan penolakan
format/ukuran. Data akun tetap tersimpan (foto tidak).

Di dev, alur yang sama lolos: objek `pengguna/profil/2d26bb84-…jpg` (111.844 B, 739×1600, magic
`FFD8FF`) ditulis ke disk `minio`, dibaca kembali, dan objek lama dihapus otomatis saat ganti foto.

### Diagnosis di server produksi

```bash
cd /path/to/kormi-backend-laravel

# 1. Konfirmasi disk & kredibilitas endpoint dari sisi server (bukan laptop)
grep -E "^(FILESYSTEM_DISK|STORAGE_UPLOAD_DISK|MINIO_ENDPOINT|MINIO_BUCKET|MINIO_REGION)=" .env
EP=$(grep -E "^MINIO_ENDPOINT" .env | cut -d= -f2); curl -s -o /dev/null -w "endpoint=%{http_code} t=%{time_total}s\n" --max-time 8 "$EP"

# 2. Tulis objek percobaan dan lihat exception asli
php artisan tinker --execute='
$d = \Illuminate\Support\Facades\Storage::disk(config("filesystems.upload"));
try { $d->put("qa/uji.txt", "ok"); echo "TULIS OK, exists=" . var_export($d->exists("qa/uji.txt"), true) . "\n"; $d->delete("qa/uji.txt"); }
catch (\Throwable $e) { echo "GAGAL: " . get_class($e) . " :: " . $e->getMessage() . "\n"; }'

# 3. Ambil stack trace pada jam uji (sekitar 17:5x WIB)
grep -nE "S3|ApiError|SignatureDoesNotMatch|AccessDenied|InvalidAccessKeyId|cURL error" storage/logs/laravel.log | tail -10
```

Tindak lanjut tergantung hasil langkah 2: `403 AccessDenied`/`InvalidAccessKeyId` → kredensial/key
MinIO produksi salah atau hanya berhak baca; `cURL error 28/7` atau timeout → server produksi tidak
sampai ke `bedasdataapi.bandungkab.go.id` (firewall/DNS); bucket tidak ada → cocokkan `MINIO_BUCKET`.

## Data uji yang tersisa (perlu ditindak admin)

- Produksi: akun `qa.reg.20261201@example.test` (nama "QA Uji Mobile Desember", peran editor-berita,
  **sudah disetujui** saat uji login) → nonaktifkan/hapus lewat Kelola User.
- Produksi: berkas sementara Livewire dari uji upload (auto-cleanup ≤5 menit; tanpa baris database —
  wizard duta tidak pernah di-submit).
- Dev: akun QA + objek fotonya sudah dihapus dan diverifikasi 0 baris; hanya berkas sementara milik
  uji ini yang dibersihkan.

## Di luar cakupan

Login sukses di browser peranti mobile asli (UA telepon) dan redirect `arahkan.mobile`;
uji throttle login (5x/60 dtk); kamera absensi (`getUserMedia`) — butuh panel Browser terlihat;
surface upload admin/berita dan angket (dihipotesiskan gagal karena sebab yang sama, belum dibuktikan
satu per satu).
