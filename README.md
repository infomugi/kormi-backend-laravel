<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Penyimpanan Berkas (Upload)

Seluruh fitur upload aplikasi (±21 menu: backend Berita, Galeri, Unduhan, Pengguna,
Pengaturan, modul KORMI Sdi/Apmo/Duta/Inorga/Event/Sapras, organisasi Pengurus/Kordik/Sejarah,
pendaftaran Duta publik, pencatatan Partisipasi, serta halaman mobile Profil, Angket, dan Absensi)
hanya menulis lewat satu gerbang: `App\Services\StorageService`.

### Disk yang dipakai

| Config | Env | Fungsi |
| --- | --- | --- |
| `filesystems.upload` | `STORAGE_UPLOAD_DISK` (bawaan `minio`) | Disk tujuan semua upload gambar & dokumen. |
| `filesystems.default` | `FILESYSTEM_DISK` (bawaan `minio` di `.env`) | Disk default framework, bukan penentu lokasi upload. |
| `livewire.temporary_file_upload.disk` | — (tetap `local`) | Penampungan sementara file Livewire sebelum diproses. |

Object storage S3-compatible (`disk: minio`, driver `s3`) didefinisikan di
`config/filesystems.php`. Variabel yang wajib diisi per environment di `.env`:

```dotenv
STORAGE_UPLOAD_DISK=minio
MINIO_ENDPOINT=https://s3.contoh-domain.go.id   # URL server S3/MinIO
MINIO_KEY=...                                    # access key
MINIO_SECRET=...                                 # secret key
MINIO_BUCKET=nama-bucket-kormi
MINIO_REGION=us-east-1
MINIO_URL=                                       # opsional, base URL publik object
```

Nilai aslinya hanya ada di `.env` (tidak di-commit); `.env.example` berisi nama variabel
dengan nilai kosong sebagai template.

### Perilaku penyimpanan

- Objek ditulis dengan nama UUID (`folder/<uuid>.<ekstensi>`) dan visibility **private**,
  sehingga tidak bisa dibuka langsung; tampilan gambar/berkas memakai **signed URL**
  dari `StorageService::getTemporaryUrl()` dengan umur bawaan **12 jam** (720 menit).
  Nilai yang disimpan di database selalu **path object**, bukan URL — jadi signed URL dibuat
  ulang setiap halaman dirender dan tidak pernah kedaluwarsa di tengah sesi (lightbox galeri
  menyimpan URL di state Alpine selama halaman terbuka).
  Pengecualian: foto yang disisipkan ke body berita lewat
  `POST /admin/berita/upload-foto-konten` disimpan sebagai embed `/berkas/berita/konten/<uuid>.jpg`;
  route publik `GET /berkas/{key}` (allowlist prefix `berita/konten`) menandatangani URL 15 menit
  lalu me-redirect (302) ke object-nya.
- Berkas lama yang nilainya sudah berupa URL absolut (`http...`) dilewatkan apa adanya,
  tidak diambil ulang dari bucket.
- Ekstensi kunci object ditentukan dari **isi berkas** (finfo, ditambah pemeriksaan isi zip
  untuk container OOXML: `word/` → `.docx`, `xl/` → `.xlsx`, `ppt/` → `.pptx`), bukan dari
  nama file yang dikirim browser. Kolom `ekstensi_berkas` di menu Unduhan memakai nilai yang
  sama sehingga badge format selalu sama dengan kunci object di bucket.
- SVG didukung dan **disanitasi** sebelum ditulis (menu Inorga & Pengaturan): elemen
  `<script>`, `<foreignObject>`, atribut `on*`, `href`/`xlink:href` berbahaya, `<style>`
  berisi `@import`/`url(http...)` dibuang; `DOCTYPE`/entitas eksternal ditolak (anti-XXE) dan
  dokumen yang akar bukan `<svg>` ditolak. Bila tidak dapat diamankan, pengguna menerima
  pesan form berbahasa Indonesia, bukan error 500. SVG ditulis sebagai `<uuid>.svg`
  dengan content type `image/svg+xml` dan tetap private.
- Ikon situs menerima `.ico` (`image/x-icon`, `image/vnd.microsoft.icon` — dikenali dari
  magic byte), `.png`, `.jpg`, `.webp`, dan `.svg`. Favicon yang tersimpan dipakai di semua
  layout lewat `\App\Models\Core\PengaturanSitus::tautanFavicon()`.
- Konfigurasi S3 yang kosong (key/secret/bucket/endpoint/region) **menghentikan upload**
  dengan pesan Indonesia "Konfigurasi penyimpanan belum lengkap ..." — aplikasi tidak
  berpura-pura berhasil lalu menulis ke disk lokal. `config/filesystems.php` sengaja **tidak**
  memberi nilai bawaan pada `MINIO_KEY`/`MINIO_SECRET`/`MINIO_BUCKET`/`MINIO_ENDPOINT`/`MINIO_REGION`
  agar lingkungan produksi tidak diam-diam menunjuk MinIO lokal.
- Setiap menu memanggil upload **lebih dulu** dan baru menghapus berkas lama setelah penulisan
  berhasil (`$old !== $new`), serta menangkap `InvalidArgumentException` (format ditolak) dan
  `RuntimeException` (konfigurasi/penyimpanan bermasalah) menjadi pesan form berbahasa
  Indonesia. Karena itu penolakan file tidak pernah menghilangkan berkas yang sedang dipakai
  dan tidak pernah memunculkan halaman 500.
- Bulk upload galeri memproses berkas satu per satu: yang ditolak dicatat pesannya, sisanya
  ditulis ke database dalam **satu transaksi**; bila transaksi gagal, object yang barusan
  ditulis ikut dihapus sehingga tidak ada foto "setengah jadi". Laporan muncul sebagai
  "2 dari 5 foto berhasil diunggah, 3 ditolak: …".
- Batas ukuran yang ditegakkan di server (browser sudah mengecilkan raster ke ≤ 1 MB / 1600 px
  lebih dulu; SVG, GIF, dan ICO dilewatkan tanpa dikompres):

  | Menu | Berkas | Maksimal |
  | --- | --- | --- |
  | Berita | gambar utama | 10 MB |
  | Galeri | foto, sampul album, bulk | 10 MB per foto |
  | Unduhan | dokumen (PDF/DOC/DOCX/XLS/XLSX/PPTX/ZIP) | 50 MB |
  | Pengguna | foto profil | 5 MB |
  | Pengaturan | logo / favicon | 5 MB / 2 MB |
  | SDI | banner program | 10 MB |
  | APMO | foto penerima | 5 MB |
  | Duta | foto duta | 5 MB |
  | Inorga | logo (termasuk SVG) | 5 MB |
  | Event | banner / logo / dokumen juknis | 10 MB / 5 MB / 50 MB |
  | Sapras | foto fasilitas | 10 MB |
  | Pengurus & Kordik | foto | 10 MB |
  | Sejarah | gambar linimasa | 10 MB |
  | Partisipasi (publik) | foto kegiatan & daftar hadir | 10 MB |
  | Pendaftaran Duta (publik) | foto | 5 MB |
  | Mobile Profil | foto akun / foto duta | 5 MB |
  | Mobile Angket | foto bukti survei | 10 MB |
  | Mobile Absensi | foto kehadiran | 10 MB |

- `php artisan storage:link` / symlink `public/storage` **tidak diperlukan** untuk upload,
  karena tidak ada menu yang memakai disk `public`.
- Isolasi test: `tests/TestCase.php` menukar setiap disk ber-driver `s3` (termasuk disk
  `filesystems.upload`) dengan `Storage::fake()`, dan `phpunit.xml` mengunci
  `STORAGE_UPLOAD_DISK=minio` + `FILESYSTEM_DISK=local`. Karena itu `php artisan test` tidak
  pernah menulis ke bucket asli; objek test mendarat di `storage/framework/testing/disks`.
  Sebuah kelas test bisa keluar dari kebijakan ini dengan
  `protected bool $fakeUploadDisk = false;`.


### Pindah ke AWS S3 atau Cloudflare R2

Ganti dua hal di `.env`, tanpa mengubah kode:

```dotenv
STORAGE_UPLOAD_DISK=s3
AWS_ACCESS_KEY_ID=...        # R2: access key ID
AWS_SECRET_ACCESS_KEY=...    # R2: secret access key
AWS_DEFAULT_REGION=auto      # R2 memakai region "auto"; AWS S3: us-east-1 dsb.
AWS_BUCKET=nama-bucket
AWS_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com   # hanya untuk R2; AWS S3 dikosongkan/sertakan saja
AWS_USE_PATH_STYLE_ENDPOINT=false
```

Bucket/endpoint lama tetap terbaca selama baris `STORAGE_UPLOAD_DISK` tidak diubah, dan
file yang sudah tersimpan tidak dipindahkan otomatis — perubahan disk hanya berlaku untuk
upload baru. Untuk pengujian tanpa bucket, isi `STORAGE_UPLOAD_DISK=local` (write test
`Storage::fake()` tetap disarankan).
