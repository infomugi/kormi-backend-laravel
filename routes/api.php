<?php

use Illuminate\Support\Facades\Route;
use App\Models\Content\Berita;
use App\Models\Kormi\Inorga;
use App\Models\Kormi\Event;
use App\Models\Kormi\Sapras;
use App\Models\Core\PengaturanSitus;
use App\Support\BerkasKonten;

/*
|--------------------------------------------------------------------------
| API Routes - KORMI Kabupaten Bandung
|--------------------------------------------------------------------------
| Menyediakan data publik untuk Mobile App, Widget Web, & Integrasi
*/

/*
|--------------------------------------------------------------------------
| Tautan berkas untuk konsumen API (M-2)
|--------------------------------------------------------------------------
| Kolom berkas di database hanya menyimpan PATH object bucket (atau URL eksternal),
| jadi kunci JSON yang sudah ada (logo_url, banner_url, foto_url, gambar_utama,
| logo_path, favicon_path, aturan_juknis_url) TETAP berisi nilai apa adanya —
| konsumen mobile/pwa membaca kunci itu dan tidak boleh berubah.
|
| Kunci baru berakhiran _tautan diletakkan di sebelahnya dan selalu berisi alamat yang
| bisa dimuat: path bucket ditandatangani 60 menit lewat StorageService::getTemporaryUrl()
| (umur default 720 menit sengaja tidak diubah), URL eksternal diteruskan apa adanya, dan
| path yang objeknya sudah hilang menjadi null — bukan URL yang pasti berujung 404.
| Hasil pengecekan keberadaan objek diingat per permintaan, sehingga satu key tidak
| pernah di-HEAD lebih dari sekali.
*/
$tautanBerkas = static function (mixed $nilai): ?string {
    static $sudahDicek = [];

    $nilai = trim((string) $nilai);

    if ($nilai === '') {
        return null;
    }

    if (preg_match('#^https?://#i', $nilai)) {
        return $nilai;
    }

    /** @var \App\Services\StorageService $layanan */
    $layanan = app(\App\Services\StorageService::class);

    if (!array_key_exists($nilai, $sudahDicek)) {
        $sudahDicek[$nilai] = $layanan->exists($nilai);
    }

    return $sudahDicek[$nilai] ? $layanan->getTemporaryUrl($nilai, 60) : null;
};

Route::prefix('v1')->middleware('throttle:60,1')->group(function () use ($tautanBerkas) {
    // 1. Pengaturan & Profil Situs
    Route::get('/pengaturan', function () use ($tautanBerkas) {
        $settings = PengaturanSitus::pluck('nilai_pengaturan', 'kunci_pengaturan');

        // logo_path/favicon_path adalah key privat bucket: nilainya dibiarkan, tautannya
        // ditambahkan sebagai kunci baru di sampingnya.
        $settings['logo_tautan'] = $tautanBerkas($settings['logo_path'] ?? null);
        $settings['favicon_tautan'] = $tautanBerkas($settings['favicon_path'] ?? null);

        return response()->json([
            'sukses' => true,
            'pesan' => 'Data profil & pengaturan KORMI',
            'data' => $settings
        ]);
    });

    // 2. Berita & Artikel
    Route::get('/berita', function () use ($tautanBerkas) {
        $cari = request('cari');
        $kategori = request('kategori');

        $berita = Berita::with('kategori')
            ->where('status_publikasi', 'published')
            ->when($cari, fn($q) => $q->where('judul', 'like', "%{$cari}%"))
            ->when($kategori, fn($q) => $q->whereHas('kategori', fn($kq) => $kq->where('slug', $kategori)))
            ->orderByDesc('tanggal_publikasi')
            ->paginate(request('per_page', 10));

        return response()->json([
            'sukses' => true,
            'data' => $berita->through(function ($item) use ($tautanBerkas) {
                // Referensi /berkas/... dibuat absolut agar konsumen API (mis. mobile
                // app) bisa memuat gambarnya; signed URL-nya tetap dicetak per permintaan.
                $item->isi_konten = BerkasKonten::keAbsolute($item->isi_konten);

                // gambar_utama tetap berisi nilai kolom apa adanya (path atau URL luar);
                // gambar_utama_tautan adalah versi yang bisa langsung dimuat.
                $item->gambar_utama_tautan = $tautanBerkas($item->gambar_utama);

                return $item;
            }),
        ]);
    });

    Route::get('/berita/{slug}', function ($slug) use ($tautanBerkas) {
        $berita = Berita::with('kategori')
            ->where('slug', $slug)
            ->where('status_publikasi', 'published')
            ->firstOrFail();

        $berita->isi_konten = BerkasKonten::keAbsolute($berita->isi_konten);
        $berita->gambar_utama_tautan = $tautanBerkas($berita->gambar_utama);

        return response()->json([
            'sukses' => true,
            'data' => $berita
        ]);
    });

    // 3. Inorga (Induk Organisasi Olahraga)
    Route::get('/inorga', function () use ($tautanBerkas) {
        $komisi = request('komisi');
        $inorga = Inorga::with('komisi')
            ->when($komisi, fn($q) => $q->whereHas('komisi', fn($kq) => $kq->where('singkatan', $komisi)))
            ->orderBy('nama_inorga')
            ->get();

        // logo_url tetap mentah seperti sekarang; logo_tautan berisi URL termuat, ditandatangani
        // oleh StorageService yang sama dengan accessor model (Inorga::getLogoGambarUrlAttribute).
        $inorga->each(function ($item) use ($tautanBerkas) {
            $item->logo_tautan = $tautanBerkas($item->logo_url);
        });

        return response()->json([
            'sukses' => true,
            'total' => $inorga->count(),
            'data' => $inorga
        ]);
    });

    // 4. Event & Klasemen Medali
    Route::get('/event', function () use ($tautanBerkas) {
        $events = Event::with(['kategoriEvent', 'cabang.inorga', 'jadwal'])
            ->where('status_publikasi', true)
            ->orderByDesc('tanggal_mulai')
            ->get();

        // Kolom berkas event hanya berisi path bucket; kunci *_tautan ditambahkan di samping
        // banner_url/logo_event_url yang dibiarkan apa adanya. Relasi jadwal tidak punya
        // kolom berkas (dipastikan: event_jadwal tanpa url/path/foto), jadi tidak ditransformasi.
        $events->each(function ($event) use ($tautanBerkas) {
            $event->banner_tautan = $tautanBerkas($event->banner_url);
            $event->logo_event_tautan = $tautanBerkas($event->logo_event_url);

            $event->cabang?->each(function ($cabang) use ($tautanBerkas) {
                $cabang->juknis_tautan = $tautanBerkas($cabang->aturan_juknis_url);

                if ($cabang->inorga) {
                    $cabang->inorga->logo_tautan = $tautanBerkas($cabang->inorga->logo_url);
                }
            });
        });

        return response()->json([
            'sukses' => true,
            'total' => $events->count(),
            'data' => $events
        ]);
    });

    Route::get('/event/{id}/klasemen', function ($id) {
        // event_klasemen_medali & ref_kecamatan tidak menyimpan kolom berkas (dipastikan
        // lewat Schema::getColumnListing), jadi tidak ada kunci yang perlu ditandatangani.
        $event = Event::findOrFail($id);
        $klasemen = $event->klasemen()
            ->with('kecamatan')
            ->orderByDesc('jumlah_emas')
            ->orderByDesc('jumlah_perak')
            ->orderByDesc('jumlah_perunggu')
            ->get();

        return response()->json([
            'sukses' => true,
            'event' => $event->judul_event,
            'tahun' => $event->tahun_edisi,
            'data' => $klasemen
        ]);
    });

    // 5. Sarana & Prasarana
    Route::get('/sapras', function () use ($tautanBerkas) {
        $kategori = request('kategori');
        $sapras = Sapras::with('kecamatan')
            ->when($kategori, fn($q) => $q->where('kategori_fasilitas', $kategori))
            ->orderBy('nama_fasilitas')
            ->get();

        // B-3 (Ronde 6): accessor Sapras sudah berganti nama menjadi foto_full_url, jadi
        // kunci lama foto_url tidak lagi terisi otomatis oleh Eloquent. Nilainya ditulis
        // eksplisit dari accessor baru sehingga bentuk respons /api/v1/sapras tetap sama:
        // foto_url = URL yang bisa dimuat (720 menit, URL eksternal, atau foto cadangan),
        // foto_tautan = URL 60 menit yang jadi null bila objeknya hilang, dan
        // foto_full_url = kunci baru hasil accessor yang nilainya identik dengan foto_url.
        $sapras->each(function ($item) use ($tautanBerkas) {
            $termuat = $item->foto_full_url;

            $item->setAttribute('foto_url', $termuat);
            $item->setAttribute('foto_full_url', $termuat);
            $item->foto_tautan = $tautanBerkas($item->getRawOriginal('foto_url'));
        });

        return response()->json([
            'sukses' => true,
            'total' => $sapras->count(),
            'data' => $sapras
        ]);
    });
});
