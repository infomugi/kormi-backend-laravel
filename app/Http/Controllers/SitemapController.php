<?php

namespace App\Http\Controllers;

use App\Models\Content\Berita;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Sitemap XML publik.
 *
 * Sengaja berupa controller (bukan closure) supaya `php artisan route:cache`
 * di entrypoint produksi tetap berhasil. Hanya halaman publik kanonik dan
 * artikel berstatus published + belum dihapus yang dicantumkan; seluruh
 * /mobile/*, /admin/*, serta URL autentikasi sengaja tidak masuk.
 */
class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $halamanStatis = [
            route('beranda'),
            route('berita'),
            route('galeri'),
            url('/sejarah'),
            url('/visi-misi'),
            url('/pengurus'),
            url('/koordinator-kecamatan'),
            url('/duta-olahraga'),
            url('/proker'),
            route('inorga'),
            route('fotradkab'),
            route('forkab'),
            route('apmo'),
            route('sdi'),
            route('sapras'),
            route('unduhan'),
            route('kontak'),
            route('dutaolahraga.daftar'),
        ];

        $artikel = Berita::query()
            ->where('status_publikasi', 'published')
            ->orderByDesc('tanggal_publikasi')
            ->get(['slug', 'diperbarui_pada'])
            ->map(static function (Berita $berita): array {
                $lastmod = null;

                if (filled($berita->diperbarui_pada)) {
                    try {
                        $lastmod = Carbon::parse($berita->diperbarui_pada)->toAtomString();
                    } catch (\Throwable $e) {
                        $lastmod = null;
                    }
                }

                return [
                    'loc' => route('berita.detail', $berita->slug),
                    'lastmod' => $lastmod,
                ];
            })
            ->all();

        $urutan = [];

        foreach ($halamanStatis as $halaman) {
            $urutan[] = ['loc' => $halaman, 'lastmod' => null];
        }

        foreach ($artikel as $baris) {
            $urutan[] = $baris;
        }

        return response()->view('sitemap', ['urutan' => $urutan], 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }
}
