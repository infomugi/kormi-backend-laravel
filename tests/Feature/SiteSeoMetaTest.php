<?php

namespace Tests\Feature;

use App\Models\Content\Berita;
use App\Models\Content\KategoriBerita;
use App\Models\Core\Pengguna;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Kontrak SEO tingkat situs (Tahap B):
 *  - setiap halaman publik desktop punya description <=160 karakter, canonical,
 *    og:type=website, og:image absolut tanpa X-Amz-, dan tepat satu <h1>;
 *  - URL kembar /tentang/* dan alias lama mengarah ke URL datar;
 *  - daftar berita: page 1/halaman berikutnya/kategori/parameter asing;
 *  - noindex hanya untuk autentikasi + area admin/CMS + halaman mobile utilitas;
 *  - /mobile/* memakai canonical ke halaman desktop dan tepat satu <h1>;
 *  - /sitemap.xml valid, hanya artikel published non-terhapus, tanpa URL internal;
 *  - aset OG bawaan 1200x630 dan favicon ringan.
 */
class SiteSeoMetaTest extends TestCase
{
    use DatabaseTransactions;

    private function kepala(string $html): string
    {
        if (! preg_match('#<head>(.*?)</head>#is', $html, $cocok)) {
            $this->fail('HTML tidak memiliki blok <head>');
        }

        return $cocok[1];
    }

    private function isiMeta(string $head, string $atribut, string $kunci): ?string
    {
        $pola = '#<meta\s+' . preg_quote($atribut, '#') . '="' . preg_quote($kunci, '#') . '"\s+content="([^"]*)"#i';

        if (! preg_match($pola, $head, $cocok)) {
            return null;
        }

        return html_entity_decode($cocok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function tautan(string $head, string $rel): ?string
    {
        if (! preg_match('#<link\s+rel="' . preg_quote($rel, '#') . '"\s+href="([^"]*)"#i', $head, $cocok)) {
            return null;
        }

        return html_entity_decode($cocok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function jumlahH1(string $html): int
    {
        preg_match_all('#<h1[\s>]#i', $html, $cocok);

        return count($cocok[0]);
    }

    private function kategoriQa(string $slug, string $nama): KategoriBerita
    {
        return KategoriBerita::create([
            'nama_kategori' => $nama,
            'slug' => $slug,
            'deskripsi' => 'Kategori penanda qa untuk uji SEO situs.',
        ]);
    }

    private function beritaQa(array $atribut = []): Berita
    {
        $acuan = DB::table('media_berita')->orderBy('id')->first();
        $this->assertNotNull($acuan, 'media_berita kosong total; butuh acuan kategori_id/penulis_id');

        $slug = $atribut['slug'] ?? 'qa-seo-situs-' . Str::lower(Str::random(10));

        DB::table('media_berita')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'kategori_id' => $acuan->kategori_id,
            'penulis_id' => $acuan->penulis_id,
            'judul' => 'QA SEO Situs ' . $slug,
            'slug' => $slug,
            'ringkasan' => 'Ringkasan penanda qa untuk sitemap dan canonical daftar berita.',
            'isi_konten' => '<p>Konten penanda qa.</p>',
            'gambar_utama' => '',
            'status_publikasi' => 'published',
            'tanggal_publikasi' => now()->subDays(2),
            'dibuat_pada' => now()->subDays(2),
            'diperbarui_pada' => now()->subMinute(),
        ], $atribut));

        return Berita::query()->where('slug', $slug)->firstOrFail();
    }

    public function test_semua_halaman_publik_desktop_punya_kontrak_meta_lengkap(): void
    {
        $halaman = [
            '/' => url('/'),
            '/berita' => route('berita'),
            '/galeri' => route('galeri'),
            '/sejarah' => url('/sejarah'),
            '/visi-misi' => url('/visi-misi'),
            '/pengurus' => url('/pengurus'),
            '/koordinator-kecamatan' => url('/koordinator-kecamatan'),
            '/duta-olahraga' => url('/duta-olahraga'),
            '/proker' => url('/proker'),
            '/inorga' => route('inorga'),
            '/fotradkab' => route('fotradkab'),
            '/forkab' => route('forkab'),
            '/apmo' => route('apmo'),
            '/sdi' => route('sdi'),
            '/sapras' => route('sapras'),
            '/unduhan' => route('unduhan'),
            '/kontak' => route('kontak'),
            '/duta-olahraga/daftar' => route('dutaolahraga.daftar'),
        ];

        foreach ($halaman as $jalur => $kanonikDiharapkan) {
            $html = $this->get($jalur)->assertOk()->getContent();
            $head = $this->kepala($html);

            $deskripsi = $this->isiMeta($head, 'name', 'description');
            $this->assertNotNull($deskripsi, $jalur . ': meta description wajib ada');
            $this->assertLessThanOrEqual(160, mb_strlen($deskripsi), $jalur . ': description >160 karakter');
            $this->assertGreaterThan(40, mb_strlen($deskripsi), $jalur . ': description terlalu pendek');
            $this->assertStringNotContainsString('lorem', Str::lower($deskripsi), $jalur . ': description placeholder');
            $this->assertNotSame(
                $this->isiMeta($head, 'property', 'og:title'),
                $deskripsi,
                $jalur . ': description tidak boleh menyalin judul'
            );

            $this->assertSame($kanonikDiharapkan, $this->tautan($head, 'canonical'), $jalur . ': canonical salah');
            $this->assertSame($kanonikDiharapkan, $this->isiMeta($head, 'property', 'og:url'), $jalur . ': og:url != canonical');
            $this->assertSame('website', $this->isiMeta($head, 'property', 'og:type'), $jalur . ': og:type harus website');
            $this->assertStringContainsString('index,follow', (string) $this->isiMeta($head, 'name', 'robots'), $jalur . ': robots harus index');

            $gambar = (string) $this->isiMeta($head, 'property', 'og:image');
            $this->assertMatchesRegularExpression('#^https?://#i', $gambar, $jalur . ': og:image wajib absolut');
            $this->assertStringNotContainsString('X-Amz-', $gambar, $jalur . ': og:image tidak boleh pre-signed');
            $this->assertNotSame('', (string) $this->isiMeta($head, 'property', 'og:image:alt'), $jalur . ': og:image:alt wajib');

            $this->assertSame(1, $this->jumlahH1($html), $jalur . ': harus tepat satu <h1> (navbar tidak boleh memakai h1)');
        }
    }

    public function test_url_kembar_tentang_dan_alias_mengarah_ke_url_datar_tanpa_redirect(): void
    {
        $kembar = [
            '/tentang/sejarah' => url('/sejarah'),
            '/tentang/visi-misi' => url('/visi-misi'),
            '/tentang/pengurus' => url('/pengurus'),
            '/tentang/koordinator-kecamatan' => url('/koordinator-kecamatan'),
            '/tentang/duta-olahraga' => url('/duta-olahraga'),
            '/tentang/program-kerja' => url('/proker'),
            '/visimisi' => url('/visi-misi'),
            '/kordikecamatan' => url('/koordinator-kecamatan'),
            '/dutaolahraga' => url('/duta-olahraga'),
            '/program-kerja' => url('/proker'),
            '/hubungi-kami' => route('kontak'),
            '/daftar-duta' => route('dutaolahraga.daftar'),
        ];

        foreach ($kembar as $jalur => $kanonik) {
            $this->get($jalur)
                ->assertOk()
                ->assertSee('<link rel="canonical" href="' . $kanonik . '">', false);
        }
    }

    public function test_canonical_daftar_berita_mengikuti_halaman_kategori_dan_mengabaikan_parameter_asing(): void
    {
        $kategori = $this->kategoriQa('qa-kategori-seo', 'QA Kategori SEO');

        for ($i = 1; $i <= 8; $i++) {
            $this->beritaQa([
                'kategori_id' => $kategori->id,
                'judul' => 'Artikel QA Kategori ' . $i,
                'slug' => 'qa-kategori-artikel-' . $i,
            ]);
        }

        $dasar = route('berita');
        $kategoriUrl = $dasar . '?kategori=qa-kategori-seo';

        $halaman1 = $this->get('/berita')->assertOk();
        $html1 = $halaman1->getContent();
        $head1 = $this->kepala($html1);
        $this->assertSame($dasar, $this->tautan($head1, 'canonical'), 'halaman 1 harus canonical tanpa ?page');
        $this->assertNull($this->tautan($head1, 'prev'), 'halaman 1 tidak punya prev');
        $this->assertSame($dasar . '?page=2', $this->tautan($head1, 'next'), 'halaman 1 harus punya rel=next absolut');

        $this->get('/berita?page=1')->assertOk()->assertSee(
            '<link rel="canonical" href="' . $dasar . '">',
            false
        );

        $halaman2 = $this->get('/berita?page=2')->assertOk();
        $head2 = $this->kepala($halaman2->getContent());
        $this->assertSame($dasar . '?page=2', $this->tautan($head2, 'canonical'), 'halaman 2 self-canonical');
        $this->assertSame($dasar, $this->tautan($head2, 'prev'), 'halaman 2 prev ke halaman 1 bersih');
        $this->assertStringContainsString('Halaman 2', strip_tags($halaman2->getContent()), 'judul halaman 2 wajib bersufiks Halaman 2');

        $kategoriRespon = $this->get('/berita?kategori=qa-kategori-seo')->assertOk();
        $headKategori = $this->kepala($kategoriRespon->getContent());
        $this->assertSame($kategoriUrl, $this->tautan($headKategori, 'canonical'), 'kategori self-canonical dengan query dinormalkan');
        $this->assertStringContainsString('QA Kategori SEO', (string) $this->isiMeta($headKategori, 'property', 'og:title'));
        $this->assertStringContainsString('QA Kategori SEO', (string) $this->isiMeta($headKategori, 'name', 'description'));

        $halamanKategori2 = $this->get('/berita?kategori=qa-kategori-seo&page=2')->assertOk();
        $headKategori2 = $this->kepala($halamanKategori2->getContent());
        $this->assertSame($kategoriUrl . '&page=2', $this->tautan($headKategori2, 'canonical'));
        $this->assertStringContainsString('Halaman 2', strip_tags($halamanKategori2->getContent()));

        // Parameter pencarian / asing tidak menggeser canonical.
        $this->get('/berita?search=apmo&page=3')->assertOk()->assertSee(
            '<link rel="canonical" href="' . $dasar . '">',
            false
        );
        $this->get('/berita?q=abc')->assertOk()->assertSee(
            '<link rel="canonical" href="' . $dasar . '">',
            false
        );
        $this->get('/berita?kategori=tidak-ada')->assertOk()->assertSee(
            '<link rel="canonical" href="' . $dasar . '">',
            false
        );
        $this->get('/berita/')->assertOk()->assertSee(
            '<link rel="canonical" href="' . $dasar . '">',
            false
        );
    }

    public function test_noindex_hanya_di_autentikasi_dan_area_internal(): void
    {
        $noindex = [
            '/login',
            '/admin/masuk',
            '/admin/daftar',
            '/admin/lupa-password',
            '/admin/reset-password',
            '/mobile/login',
            '/mobile/lupa-password',
            '/mobile/daftar',
        ];

        foreach ($noindex as $jalur) {
            $head = $this->kepala($this->get($jalur)->assertOk()->getContent());
            $robots = (string) $this->isiMeta($head, 'name', 'robots');
            $this->assertStringContainsString('noindex', $robots, $jalur . ': harus noindex');
            $this->assertStringContainsString('follow', $robots, $jalur . ': noindex harus tetap follow');
        }

        $terindeks = [
            '/' => 'index,follow',
            '/berita' => 'index,follow',
            '/mobile/beranda' => 'index,follow',
            '/mobile/daftar-duta' => 'index,follow',
        ];

        foreach ($terindeks as $jalur => $robot) {
            $head = $this->kepala($this->get($jalur)->assertOk()->getContent());
            $robots = (string) $this->isiMeta($head, 'name', 'robots');
            $this->assertStringContainsString($robot, $robots, $jalur . ': harus indexable');
            $this->assertStringNotContainsString('noindex', $robots, $jalur . ': keliru noindex');
        }

        // Layout CMS/admin terautentikasi juga wajib noindex.
        $admin = Pengguna::query()->orderBy('id')->first();
        $this->assertNotNull($admin, 'butuh satu pengguna untuk memeriksa layout admin');
        $headAdmin = $this->kepala($this->actingAs($admin)->get('/admin')->assertOk()->getContent());
        $this->assertStringContainsString('noindex', (string) $this->isiMeta($headAdmin, 'name', 'robots'));
    }

    public function test_mobile_publik_canonical_desktop_dan_tepat_satu_h1(): void
    {
        $berita = $this->beritaQa(['slug' => 'qa-mobile-seo-satu']);

        $halaman = [
            '/mobile/beranda' => route('beranda'),
            '/mobile/berita' => route('berita'),
            '/mobile/direktori-duta' => url('/duta-olahraga'),
            '/mobile/daftar-duta' => route('dutaolahraga.daftar'),
            '/mobile/berita/' . $berita->slug => route('berita.detail', $berita->slug),
            '/mobile/login' => null,
        ];

        foreach ($halaman as $jalur => $kanonik) {
            $html = $this->get($jalur)->assertOk()->getContent();
            $head = $this->kepala($html);

            if ($kanonik !== null) {
                $this->assertSame($kanonik, $this->tautan($head, 'canonical'), $jalur . ': canonical wajib ke desktop');
            }

            $this->assertSame(1, $this->jumlahH1($html), $jalur . ': tepat satu <h1>');
        }

        // Visual tidak berubah: judul artikel mobile tetap memakai kelas tipografi lama.
        $this->get('/mobile/berita/' . $berita->slug)
            ->assertOk()
            ->assertSee('<h1 class="kd-article-title">', false);
    }

    public function test_sitemap_hanya_artikel_published_dan_tanpa_url_internal(): void
    {
        $terbit = $this->beritaQa([
            'slug' => 'qa-sitemap-terbit',
            'diperbarui_pada' => Carbon::parse('2026-12-01 10:00:00'),
        ]);
        $draf = $this->beritaQa([
            'slug' => 'qa-sitemap-draf',
            'status_publikasi' => 'draft',
        ]);
        $terhapus = $this->beritaQa([
            'slug' => 'qa-sitemap-terhapus',
        ]);
        $terhapus->delete();

        $respon = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringContainsString('application/xml', (string) $respon->headers->get('Content-Type'));

        $isi = $respon->getContent();
        $xml = simplexml_load_string($isi);
        $this->assertNotFalse($xml, 'sitemap bukan XML valid');
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getNamespaces()[''] ?? null);

        $locs = [];
        $lastmod = [];

        foreach ($xml->url as $url) {
            $locs[] = (string) $url->loc;
            if (isset($url->lastmod)) {
                $lastmod[(string) $url->loc] = (string) $url->lastmod;
            }
        }

        $this->assertContains(route('berita.detail', $terbit->slug), $locs);
        $this->assertContains(route('beranda'), $locs);
        $this->assertContains(route('berita'), $locs);
        $this->assertNotContains(route('berita.detail', $draf->slug), $locs, 'draft tidak boleh masuk sitemap');
        $this->assertNotContains(route('berita.detail', $terhapus->slug), $locs, 'soft-deleted tidak boleh masuk sitemap');

        $this->assertSame(
            $terbit->diperbarui_pada instanceof \DateTimeInterface
                ? Carbon::parse($terbit->diperbarui_pada)->toAtomString()
                : Carbon::parse($terbit->diperbarui_pada)->toAtomString(),
            $lastmod[route('berita.detail', $terbit->slug)] ?? null,
            'lastmod artikel wajib diperbarui_pada'
        );

        foreach ($locs as $loc) {
            $this->assertMatchesRegularExpression('#^https?://#i', $loc, 'loc wajib absolut: ' . $loc);
            $this->assertStringNotContainsString('/mobile/', $loc);
            $this->assertStringNotContainsString('/admin', $loc);
            $this->assertStringNotContainsString('/login', $loc);
        }
    }

    public function test_aset_og_bawaan_favicon_dan_robots(): void
    {
        $og = public_path('assets/image/og-default.jpg');
        $favicon = public_path('assets/image/favicon.png');

        $this->assertFileExists($og);
        $this->assertFileExists($favicon);

        $ukuranOg = getimagesize($og);
        $this->assertSame([1200, 630], [$ukuranOg[0], $ukuranOg[1]], 'og-default harus 1200x630');
        $this->assertLessThanOrEqual(300 * 1024, filesize($og), 'og-default harus <=300 KB');

        $ukuranFavicon = getimagesize($favicon);
        $this->assertSame([64, 64], [$ukuranFavicon[0], $ukuranFavicon[1]], 'favicon harus 64x64');
        $this->assertLessThanOrEqual(32 * 1024, filesize($favicon), 'favicon harus <=32 KB');

        $this->assertSame('assets/image/og-default.jpg', config('seo.default_image'));

        $this->assertStringContainsString(
            'assets/image/favicon.png',
            $this->kepala($this->get('/')->assertOk()->getContent()),
            'layout publik harus memakai favicon ringan'
        );

        $robots = file_get_contents(public_path('robots.txt'));
        $this->assertStringContainsString('Sitemap: https://kormibdg.id/sitemap.xml', $robots);
    }
}
