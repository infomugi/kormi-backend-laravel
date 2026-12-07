<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Livewire Backend
use App\Http\Controllers\Backend\Apmo\ExportWilayahApmoController;
use App\Http\Controllers\Backend\Apmo\UnduhPdfIsianApmoController;
use App\Livewire\Backend\Auth\Masuk;
use App\Livewire\Backend\Auth\Daftar;
use App\Livewire\Backend\Auth\LupaPassword;
use App\Livewire\Backend\Dashboard;
use App\Livewire\Backend\Berita\BeritaKelola;
use App\Livewire\Backend\Berita\BeritaForm;
use App\Livewire\Backend\Galeri\GaleriKelola;
use App\Livewire\Backend\Unduhan\UnduhanKelola;
use App\Livewire\Backend\Kormi\Inorga\InorgaKelola;
use App\Livewire\Backend\Kormi\Duta\DutaKelola;
use App\Livewire\Backend\Kormi\Event\KlasemenKelola;
use App\Livewire\Backend\Kormi\Event\EventKelola;
use App\Livewire\Backend\Kormi\Sapras\SaprasKelola;
use App\Livewire\Backend\Kormi\Sdi\SdiKelola;
use App\Livewire\Backend\Kormi\Apmo\ApmoKelola;
use App\Livewire\Backend\Kormi\Apmo\ApmoSurveiWilayah;
use App\Livewire\Backend\Pengguna\PenggunaKelola;
use App\Livewire\Backend\Pengguna\PeranKelola;
use App\Livewire\Backend\Pengaturan\PengaturanKelola;
use App\Livewire\Backend\Pengaturan\MenuKelola;
use App\Livewire\Backend\Kormi\Organisasi\SejarahKelola;
use App\Livewire\Backend\Kormi\Organisasi\VisiMisiKelola;
use App\Livewire\Backend\Kormi\Organisasi\PengurusKelola;
use App\Livewire\Backend\Kormi\Organisasi\KordikKelola;
use App\Livewire\Backend\Kormi\Organisasi\ProkerKelola;
use App\Livewire\Backend\Kormi\Partisipasi\PartisipasiKelola;
use App\Livewire\Backend\Kormi\Partisipasi\PartisipasiStatistik;

/*
|--------------------------------------------------------------------------
| Backend CMS Routes & Authentication
|--------------------------------------------------------------------------
*/

// Bypass Login — HANYA aktif di environment local/development
if (app()->environment('local', 'development')) {
    Route::get('/private-infomugi', function () {
        $admin = \App\Models\Core\Pengguna::where('email', 'admin@kormibdg.id')->first();
        if (!$admin) {
            $admin = \App\Models\Core\Pengguna::first();
        }
        if ($admin) {
            Auth::login($admin);
            request()->session()->regenerate();
            return redirect()->route('admin.dashboard');
        }
        return redirect()->route('login')->with('error', 'Akun admin belum tersedia di database.');
    })->name('admin.bypass');
}

Route::prefix('admin')->group(function () {
    Route::get('/masuk', Masuk::class)->name('admin.masuk');
    Route::get('/login', Masuk::class);
    Route::get('/daftar', Daftar::class)->name('admin.daftar')->middleware('arahkan.mobile:mobile.daftar');
    Route::get('/register', Daftar::class)->middleware('arahkan.mobile:mobile.daftar');
    Route::get('/lupa-password', LupaPassword::class)->name('admin.lupa-password')->middleware('arahkan.mobile:mobile.lupa-password');
    Route::get('/forgot-password', LupaPassword::class)->middleware('arahkan.mobile:mobile.lupa-password');
    Route::get('/reset-password', LupaPassword::class)->middleware('arahkan.mobile:mobile.lupa-password');
    
    Route::post('/masuk', function () {
        request()->validate([
            'email' => 'required|email',
            'kata_sandi' => 'required|min:4',
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'kata_sandi.required' => 'Kata sandi wajib diisi.',
            'kata_sandi.min' => 'Kata sandi minimal berisi :min karakter.',
        ]);

        $email = strtolower(trim(request('email')));
        $password = request('kata_sandi') ?? request('password');
        $remember = request()->boolean('ingat_saya');
        $throttleKey = 'login-attempt:' . request()->ip() . '|' . $email;

        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn($throttleKey);
            return back()->withInput()->withErrors([
                'email' => "Terlalu banyak percobaan masuk yang gagal. Silakan coba lagi dalam {$seconds} detik."
            ]);
        }

        $user = \App\Models\Core\Pengguna::where('email', $email)->first();
        if (!$user) {
            \Illuminate\Support\Facades\RateLimiter::hit($throttleKey, 60);
            return back()->withInput()->withErrors(['email' => 'Alamat email atau kata sandi yang Anda masukkan tidak sesuai.']);
        }

        if (isset($user->status_aktif) && !$user->status_aktif) {
            return back()->withInput()->withErrors(['email' => 'Akun Anda belum disetujui oleh Administrator KORMI atau sedang dinonaktifkan. Silakan hubungi pengelola CMS.']);
        }

        if (!\Illuminate\Support\Facades\Hash::check($password, $user->kata_sandi)) {
            \Illuminate\Support\Facades\RateLimiter::hit($throttleKey, 60);
            return back()->withInput()->withErrors(['email' => 'Alamat email atau kata sandi yang Anda masukkan tidak sesuai.']);
        }

        \Illuminate\Support\Facades\RateLimiter::clear($throttleKey);

        Auth::login($user, $remember);
        try {
            $user->forceFill(['terakhir_masuk' => now()])->saveQuietly();
        } catch (\Throwable $t) {}

        request()->session()->regenerate();
        return redirect()->intended(route('admin.dashboard'));
    })->name('admin.masuk.post');
    
    Route::post('/keluar', function () {
        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();
        return redirect()->route('login');
    })->name('admin.keluar');
    
    Route::post('/logout', function () {
        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();
        return redirect()->route('login');
    });

    Route::get('/leave-impersonation', function () {
        $asalMobile = request()->query('asal') === 'mobile';

        if (session()->has('impersonator_id')) {
            $originalAdminId = session('impersonator_id');
            $originalAdmin = \App\Models\Core\Pengguna::find($originalAdminId);
            
            session()->forget(['impersonator_id', 'impersonator_name']);
            
            if ($originalAdmin) {
                Auth::login($originalAdmin);
                session()->regenerate();
                session()->flash('pesan', 'Berhasil kembali ke sesi Super Administrator (' . $originalAdmin->nama_lengkap . ').');
                return redirect()->route($asalMobile ? 'mobile.kelola-user' : 'admin.pengguna');
            }
        }
        return redirect()->route('login');
    })->name('admin.impersonate.leave');

    Route::middleware('auth')->group(function () {
        // Semua role terautentikasi dapat mengakses Dashboard
        Route::get('/', Dashboard::class)->name('admin.dashboard');
        Route::get('/dashboard', Dashboard::class);

        // 1. Modul Publikasi Media & Dokumentasi (Super Admin, Editor Berita)
        Route::middleware('peran:super-admin,editor-berita')->group(function () {
            Route::get('/berita', BeritaKelola::class)->name('admin.berita');
            Route::get('/berita/tambah', BeritaForm::class)->name('admin.berita.tambah');
            Route::get('/berita/{id}/edit', BeritaForm::class)->name('admin.berita.edit');
            Route::post('/berita/upload-foto-konten', function (\Illuminate\Http\Request $request) {
                // Raster saja. Aturan "image" saja pernah meloloskan image/svg+xml:
                // berkas tersimpan sebagai berita/konten/<uuid>.svg, sedangkan rute publik
                // /berkas/{key} hanya menyajikan ekstensi di allowlist raster
                // (App\Support\BerkasKonten::EKSTENSI_DIIZINKAN) sehingga artikel selamanya
                // 404 — dan editor menampilkan flash "berhasil". SVG juga vektor yang
                // disematkan langsung ke halaman, jadi penolakan di sini ganda manfaatnya.
                $raster = implode(',', \App\Support\BerkasKonten::EKSTENSI_DIIZINKAN);

                $request->validate(
                    ['foto' => 'required|image|mimes:' . $raster . '|max:10240'],
                    [
                        'foto.required' => 'Berkas gambar belum dipilih.',
                        'foto.image' => 'Foto artikel harus berupa berkas gambar (bukan dokumen atau arsip).',
                        'foto.mimes' => 'Format foto artikel harus salah satu dari: ' . strtoupper(str_replace(',', ', ', $raster)) . '. Maksimal 10 MB.',
                        'foto.max' => 'Ukuran foto artikel maksimal 10 MB.',
                    ]
                );

                /** @var \App\Services\StorageService $storage */
                $storage = app(\App\Services\StorageService::class);

                // Penjaga kedua, dieksekusi SEBELUM ada objek apa pun ditulis: ekstensi
                // kunci yang akan dipakai uploadGambar() harus termasuk allowlist serve.
                $file = $request->file('foto');
                $mimeKonten = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
                $ekstensiKunci = \App\Services\StorageService::ekstensiKunciGambar($mimeKonten);

                if ($ekstensiKunci === null || !in_array($ekstensiKunci, \App\Support\BerkasKonten::EKSTENSI_DIIZINKAN, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Format foto tidak didukung untuk konten artikel ('
                            . ($ekstensiKunci ? '.' . strtoupper($ekstensiKunci) : 'isi berkas bukan gambar')
                            . '). Gunakan JPG, JPEG, PNG, WEBP, atau GIF — maksimal 10 MB.',
                    ], 422);
                }

                try {
                    $path = $storage->uploadGambar($file, 'berita/konten');
                } catch (\InvalidArgumentException $e) {
                    // Ditolak validasi konten (format/polyglot) — pesan Indonesia, bukan 500.
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage(),
                    ], 422);
                } catch (\RuntimeException $e) {
                    // Gangguan penyimpanan: gagal secara jelas, jangan kembalikan path semu.
                    report($e);

                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage(),
                    ], 502);
                }

                // Yang ditanam ke naskah hanya referensi path. Signed URL dicetak ulang oleh
                // rute publik /berkas/{key} setiap halaman dibuka, jadi tidak ada URL bertanda
                // tangan berumur 1 tahun yang tersimpan permanen di dalam isi_konten.
                return response()->json([
                    'success' => true,
                    'path' => $path,
                    'url' => \App\Support\BerkasKonten::pathEmbed($path),
                ]);
            })->name('admin.berita.upload-foto-konten');
            Route::get('/galeri', GaleriKelola::class)->name('admin.galeri');
            Route::get('/unduhan', UnduhanKelola::class)->name('admin.unduhan');
        });

        // 2. Modul Wilayah, Duta, Venue, & Kordik (Super Admin, Admin KORCAM)
        Route::middleware('peran:super-admin,admin-korcam')->group(function () {
            Route::get('/duta', DutaKelola::class)->name('admin.duta');
            Route::get('/kordik', KordikKelola::class)->name('admin.kordik');
            Route::get('/sapras', SaprasKelola::class)->name('admin.sapras');
        });

        // 3. Modul Induk Organisasi, Event, & Klasemen (Super Admin, Admin INORGA)
        Route::middleware('peran:super-admin,admin-inorga')->group(function () {
            Route::get('/inorga', InorgaKelola::class)->name('admin.inorga');
            Route::get('/event', EventKelola::class)->name('admin.event');
            Route::get('/klasemen', KlasemenKelola::class)->name('admin.klasemen');
        });

        // 4. Modul Khusus Super Administrator (Pengguna, Organisasi, APMO, SDI, Pengaturan)
        Route::middleware('peran:super-admin')->group(function () {
            Route::get('/sdi', SdiKelola::class)->name('admin.sdi');
            Route::get('/apmo', ApmoKelola::class)->name('admin.apmo');
            Route::get('/apmo/wilayah', ApmoSurveiWilayah::class)->name('admin.apmo.wilayah')->middleware('arahkan.mobile:mobile.apmo.wilayah');
            // Ekspor .xlsx: sengaja tanpa arahkan.mobile dan tanpa middleware Livewire, karena
            // tautannya adalah unduhan berkas biasa. Nav admin sudah memakai wildcard
            // 'admin.apmo.wilayah*' sehingga tombol ini tidak perlu didaftarkan di menu.
            Route::get('/apmo/wilayah/export', ExportWilayahApmoController::class)->name('admin.apmo.wilayah.export');
            // Unduh PDF satu isian: tautan <a href> biasa, tanpa arahkan.mobile, karena ini
            // permukaan admin desktop dan berkas yang dikirim bukan halaman Livewire.
            Route::get('/apmo/wilayah/isian/{isian}/pdf', UnduhPdfIsianApmoController::class)->name('admin.apmo.wilayah.isian.pdf');
            Route::get('/partisipasi', PartisipasiKelola::class)->name('admin.partisipasi.log');
            Route::get('/partisipasi/statistik', PartisipasiStatistik::class)->name('admin.partisipasi.statistik');
            Route::get('/pengguna', PenggunaKelola::class)->name('admin.pengguna');
            Route::get('/users', PenggunaKelola::class);
            Route::get('/peran', PeranKelola::class)->name('admin.peran');
            Route::get('/roles', PeranKelola::class);
            Route::get('/pengaturan', PengaturanKelola::class)->name('admin.pengaturan');
            Route::get('/menu', MenuKelola::class)->name('admin.menu');
            Route::get('/sejarah', SejarahKelola::class)->name('admin.sejarah');
            Route::get('/visi-misi', VisiMisiKelola::class)->name('admin.visimisi');
            Route::get('/pengurus', PengurusKelola::class)->name('admin.pengurus');
            Route::get('/proker', ProkerKelola::class)->name('admin.proker');
        });
    });
});
