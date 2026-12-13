<?php

use Illuminate\Support\Facades\Route;

// Livewire Frontend
use App\Livewire\Frontend\Auth\Masuk;
use App\Livewire\Frontend\Beranda;
use App\Livewire\Frontend\Kontak;
use App\Livewire\Frontend\Kormi\Tentang\Sejarah;
use App\Livewire\Frontend\Kormi\Tentang\VisiMisi;
use App\Livewire\Frontend\Kormi\Tentang\Pengurus;
use App\Livewire\Frontend\Kormi\Tentang\Kordik;
use App\Livewire\Frontend\Kormi\Tentang\DutaOlahragaIndex;
use App\Livewire\Frontend\Kormi\Tentang\DutaOlahragaDaftar;
use App\Livewire\Frontend\Kormi\Tentang\Proker;
use App\Livewire\Frontend\Kormi\Inorga\InorgaIndex;
use App\Livewire\Frontend\Kormi\Event\Fotradkab;
use App\Livewire\Frontend\Kormi\Event\Forkab;
use App\Livewire\Frontend\Kormi\Informasi\Apmo;
use App\Livewire\Frontend\Kormi\Informasi\Sdi;
use App\Livewire\Frontend\Kormi\Informasi\Sapras;
use App\Livewire\Frontend\Media\BeritaIndex;
use App\Livewire\Frontend\Media\BeritaDetail;
use App\Livewire\Frontend\Media\GaleriIndex;
use App\Livewire\Frontend\Unduhan\UnduhanIndex;
use App\Http\Controllers\BerkasController;

/*
|--------------------------------------------------------------------------
| Frontend Routes - Portal Publik KORMI Kabupaten Bandung
|--------------------------------------------------------------------------
*/

Route::get('/', Beranda::class)->name('beranda');

/*
| Foto yang disematkan di dalam naskah berita.
|--------------------------------------------------------------------------
| isi_konten hanya menyimpan path object (contoh: /berkas/berita/konten/x.jpg).
| Rute publik ini mencetak signed URL baru setiap halaman dibuka lalu me-redirect
| ke object storage, sehingga tidak ada tanda tangan berumur setahun yang tertanam
| di database. Batasan prefix & format dijaga App\Support\BerkasKonten.
*/
Route::get('/berkas/{key}', [BerkasController::class, 'tampilkan'])
    ->where('key', '[^?#]{1,300}')
    ->name('berkas');

// Autentikasi publik (kloning tampilan /admin/masuk)
Route::get('/login', Masuk::class)->name('login')->middleware('arahkan.mobile:mobile.login');

// Halaman versi mobile (tanpa navbar/footer situs)
Route::prefix('mobile')->group(function () {
    Route::get('/beranda', \App\Livewire\Mobile\Beranda::class)->name('mobile.beranda');
    Route::get('/direktori-duta', \App\Livewire\Mobile\DirektoriDuta::class)->name('mobile.direktori-duta');
    Route::get('/login', \App\Livewire\Mobile\Masuk::class)->name('mobile.login');
    Route::get('/lupa-password', \App\Livewire\Mobile\LupaPassword::class)->name('mobile.lupa-password');
    Route::get('/daftar', \App\Livewire\Mobile\Daftar::class)->name('mobile.daftar');
    Route::get('/daftar-duta', \App\Livewire\Mobile\DaftarDuta::class)->name('mobile.daftar-duta');
    Route::get('/berita', \App\Livewire\Mobile\Berita::class)->name('mobile.berita');
    Route::get('/berita/{slug}', \App\Livewire\Mobile\BeritaDetail::class)->name('mobile.berita.detail');
    Route::get('/angket', \App\Livewire\Mobile\Angket::class)->name('mobile.angket');
    Route::get('/angket/{isian}/ubah', \App\Livewire\Mobile\Angket::class)
        ->name('mobile.angket.ubah')
        ->middleware('auth');
    Route::get('/layanan', \App\Livewire\Mobile\Layanan::class)->name('mobile.layanan')->middleware('auth');
    Route::get('/absensi', \App\Livewire\Mobile\Absensi::class)->name('mobile.absensi')->middleware('auth');
    Route::get('/profil', \App\Livewire\Mobile\Profil::class)->name('mobile.profil')->middleware('auth');
    Route::get('/laporan', \App\Livewire\Mobile\Laporan::class)->name('mobile.laporan')->middleware('auth');
    Route::get('/laporan/{isian}/pdf', \App\Http\Controllers\Mobile\LaporanApmoPdfController::class)
        ->name('mobile.laporan.pdf')
        ->middleware('auth');
    Route::get('/laporan/wilayah/{lingkup}/pdf', \App\Http\Controllers\Mobile\LaporanWilayahPdfController::class)
        ->name('mobile.laporan.wilayah.pdf')
        ->middleware('auth');
    Route::get('/dashboard', \App\Livewire\Mobile\Dashboard::class)->name('mobile.dashboard')->middleware('auth');
    Route::get('/persetujuan', \App\Livewire\Mobile\Persetujuan::class)->name('mobile.persetujuan')->middleware('auth');
    Route::get('/kelola-user', \App\Livewire\Mobile\KelolaUser::class)->name('mobile.kelola-user')->middleware(['auth', 'peran:super-admin']);
    Route::get('/apmo/wilayah', \App\Livewire\Mobile\ApmoWilayah::class)->name('mobile.apmo.wilayah')->middleware('auth');
});

// 1. Tentang Kami
Route::prefix('tentang')->group(function () {
    Route::get('/sejarah', Sejarah::class)->name('sejarah');
    Route::get('/visi-misi', VisiMisi::class)->name('visimisi');
    Route::get('/pengurus', Pengurus::class)->name('pengurus');
    Route::get('/koordinator-kecamatan', Kordik::class)->name('kordikecamatan');
    Route::get('/duta-olahraga', DutaOlahragaIndex::class)->name('dutaolahraga');
    Route::get('/program-kerja', Proker::class)->name('proker');
});

// Alias direct routes
Route::get('/sejarah', Sejarah::class);
Route::get('/visimisi', VisiMisi::class);
Route::get('/visi-misi', VisiMisi::class);
Route::get('/pengurus', Pengurus::class);
Route::get('/kordikecamatan', Kordik::class);
Route::get('/koordinator-kecamatan', Kordik::class);
Route::get('/duta-olahraga', DutaOlahragaIndex::class);
Route::get('/dutaolahraga', DutaOlahragaIndex::class);

// Pendaftaran Duta Olahraga (publik, wizard multistep)
Route::middleware(['arahkan.mobile:mobile.daftar-duta', 'throttle:30,1'])->group(function () {
    Route::get('/duta-olahraga/daftar', DutaOlahragaDaftar::class)->name('dutaolahraga.daftar');
    Route::get('/tentang/duta-olahraga/daftar', DutaOlahragaDaftar::class);
    Route::get('/daftar-duta', DutaOlahragaDaftar::class);
});
Route::get('/proker', Proker::class);
Route::get('/program-kerja', Proker::class);

// Alias lama yang sudah beredar/masuk menu produksi. Redirect permanen agar
// tautan mati tidak 404; URL kanonik tetap /koordinator-kecamatan.
// Route::redirect bukan closure, jadi aman untuk `route:cache`.
Route::redirect('/kordik-kecamatan', '/koordinator-kecamatan', 301);

// 2. Informasi & Inorga
Route::get('/inorga', InorgaIndex::class)->name('inorga');
Route::get('/fotradkab', Fotradkab::class)->name('fotradkab');
Route::get('/forkab', Forkab::class)->name('forkab');
Route::get('/apmo', Apmo::class)->name('apmo');
Route::get('/sdi', Sdi::class)->name('sdi');
Route::get('/sapras', Sapras::class)->name('sapras');

// 3. Media
Route::get('/berita', BeritaIndex::class)->name('berita');
Route::get('/berita/{slug}', BeritaDetail::class)->name('berita.detail');

// Gambar sampul publik yang stabil untuk og:image (bukan pre-signed URL).
// Wajib controller (bukan closure) agar `route:cache` di entrypoint produksi tetap jalan.
//
// Dikeluarkan dari sesi/CSRF: responsnya `Cache-Control: public, max-age=86400`
// dan dipakai crawler (Facebook/WhatsApp/X) yang tidak punya sesi. Selama rute
// ini masih memakai StartSession + ValidateCsrfToken, setiap permintaan gambar
// ikut menulis Set-Cookie: laravel_session + XSRF-TOKEN — cookie pribadi pada
// respons yang boleh di-cache bersama, dan dua query sesi per artikel untuk
// halaman yang hanya mengembalikan bytes statis. Rute ini tidak membaca
// session(), tidak punya form, dan tidak memakai fitur Livewire apa pun,
// jadi tanpa sesi ia tetap utuh. EncryptCookies dan SubstituteBindings sengaja
// dipertahankan (bukan middleware sesi).
Route::get('/berita/{slug}/gambar', \App\Http\Controllers\BeritaGambarController::class)
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ])
    ->name('berita.gambar');

Route::get('/galeri', GaleriIndex::class)->name('galeri');

// Sitemap publik (controller, bukan closure, agar route:cache tetap jalan).
Route::get('/sitemap.xml', \App\Http\Controllers\SitemapController::class)->name('sitemap');

// 4. Unduhan & Kontak
Route::get('/unduhan', UnduhanIndex::class)->name('unduhan');
Route::get('/kontak', Kontak::class)->name('kontak');
Route::get('/hubungi-kami', Kontak::class);

// 5. Modul Partisipasi Olahraga Masyarakat (APMO Tracker)
Route::middleware(['auth', 'throttle:60,1'])->prefix('partisipasi')->group(function () {
    Route::get('/catat', \App\Livewire\Frontend\Kormi\Partisipasi\PartisipasiInput::class)->name('partisipasi.catat');
    Route::get('/duta', \App\Livewire\Frontend\Kormi\Partisipasi\PartisipasiDutaInput::class)->name('partisipasi.duta');
    Route::get('/riwayat', \App\Livewire\Frontend\Kormi\Partisipasi\PartisipasiRiwayat::class)->name('partisipasi.riwayat');
});
