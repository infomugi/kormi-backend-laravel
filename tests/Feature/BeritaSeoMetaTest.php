<?php

namespace Tests\Feature;

use App\Models\Content\Berita;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regresi SEO / share preview halaman detail berita (Stage A).
 *
 * Kontrak yang dijaga:
 *  1. og:image, og:description, canonical, twitter:card, dan JSON-LD NewsArticle
 *     benar-benar dirender server-side di <head>.
 *  2. og:image memakai URL absolut yang STABIL (rute /berita/{slug}/gambar),
 *     identik antar-render, tanpa parameter X-Amz-*.
 *  3. Deskripsi diambil dari isi artikel bila kolom ringkasan terlalu pendek
 *     (data produksi: "FORMASPROV JABAR"), maksimal 160 karakter.
 *  4. Tanpa cover / sampul non-raster → gambar brand config('seo.default_image'),
 *     bukan URL Unsplash generik dan bukan event-card-bg 1 MB.
 *  5. Rute gambar: hanya artikel published. Draft/soft-deleted/slug asing/
 *     ekstensi non-image/traversal → 404. Sampul kosong, objek hilang, atau
 *     stream gagal pada artikel published → 302 ke gambar brand dengan
 *     Cache-Control pendek. URL eksternal → redirect. Rute tidak menaikkan
 *     jumlah_dilihat dan tidak menulis cookie sesi.
 *  6. JSON-LD di-encode dengan JSON_HEX_TAG sehingga konten artikel tidak bisa
 *     memecah tag <script>.
 *
 * Tidak menyentuh bucket asli: tests/TestCase.php sudah memfaked disk upload.
 */
class BeritaSeoMetaTest extends TestCase
{
    use DatabaseTransactions;

    private function buatBerita(array $atribut = []): Berita
    {
        $acuan = DB::table('media_berita')->orderBy('id')->first();
        $this->assertNotNull($acuan, 'media_berita kosong total; butuh baris acuan untuk FK kategori_id/penulis_id');

        $slug = $atribut['slug'] ?? 'qa-seo-' . Str::lower(Str::random(10));

        $baris = array_merge([
            'id' => (string) Str::uuid(),
            'kategori_id' => $acuan->kategori_id,
            'penulis_id' => $acuan->penulis_id,
            'judul' => 'QA SEO ' . $slug,
            'slug' => $slug,
            'ringkasan' => 'FORMASPROV JABAR',
            'isi_konten' => '<p>Bupati Bandung melepas 1.150 pegiat KORMI dalam acara pembinaan olahraga masyarakat '
                . 'yang digelar di lapangan utama. Kegiatan ini menjadi bagian dari persiapan menuju FORKAB 2026 '
                . 'dan menargetkan partisipasi warga di seluruh kecamatan.</p>',
            'gambar_utama' => 'https://images.unsplash.com/photo-qa-seo.jpg',
            'keterangan_gambar' => 'Bupati lepas kontingen Kab Bandung',
            'status_publikasi' => 'published',
            'tanggal_publikasi' => now()->subDay(),
            'dibuat_pada' => now()->subDay(),
            'diperbarui_pada' => now(),
        ], $atribut);

        DB::table('media_berita')->insert($baris);

        return Berita::query()->whereKey($baris['id'])->firstOrFail();
    }

    private function kepala(string $html): string
    {
        $mulai = stripos($html, '<head>');
        $selesai = stripos($html, '</head>');

        $this->assertNotFalse($mulai, 'HTML tidak punya <head>');
        $this->assertNotFalse($selesai, 'HTML tidak punya </head>');

        return substr($html, $mulai, $selesai - $mulai);
    }

    private function isiMeta(string $head, string $atribut, string $kunci): ?string
    {
        $pola = '#<meta\s+' . $atribut . '="' . preg_quote($kunci, '#') . '"\s+content="([^"]*)"#i';

        if (! preg_match($pola, $head, $cocok)) {
            return null;
        }

        return html_entity_decode($cocok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function tautanCanonical(string $head): ?string
    {
        if (! preg_match('#<link\s+rel="canonical"\s+href="([^"]*)"#i', $head, $cocok)) {
            return null;
        }

        return html_entity_decode($cocok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return array<string, mixed> */
    private function jsonLd(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '#<script type="application/ld\+json">(.*?)</script>#s',
            $html,
            'JSON-LD NewsArticle tidak ditemukan'
        );

        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $cocok);

        return json_decode($cocok[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_halaman_artikel_memancarkan_meta_share_dan_json_ld(): void
    {
        $berita = $this->buatBerita();

        $respons = $this->get('/berita/' . $berita->slug)->assertOk();
        $html = $respons->getContent();
        $head = $this->kepala($html);

        $this->assertSame(1, substr_count($html, '<title'), 'halaman tidak boleh punya lebih dari satu <title>');

        $this->assertSame($berita->judul, $this->isiMeta($head, 'property', 'og:title'));
        $this->assertSame(route('berita.detail', $berita->slug), $this->tautanCanonical($head), 'canonical wajib route detail');
        $this->assertSame(route('berita.detail', $berita->slug), $this->isiMeta($head, 'property', 'og:url'));
        $this->assertSame('summary_large_image', $this->isiMeta($head, 'name', 'twitter:card'));
        $this->assertSame('article', $this->isiMeta($head, 'property', 'og:type'));
        $this->assertNotNull($this->isiMeta($head, 'property', 'article:published_time'));
        $this->assertNotNull($this->isiMeta($head, 'property', 'article:section'));
        $this->assertStringContainsString('index,follow', (string) $this->isiMeta($head, 'name', 'robots'));

        $ld = $this->jsonLd($html);
        $this->assertSame('https://schema.org', $ld['@context'] ?? null);
        $this->assertSame('NewsArticle', $ld['@type'] ?? null);
        $this->assertSame($berita->judul, $ld['headline'] ?? null);
        $this->assertSame('id-ID', $ld['inLanguage'] ?? null);
        $this->assertSame(route('berita.detail', $berita->slug), $ld['mainEntityOfPage']['@id'] ?? null);
        $this->assertSame('Person', $ld['author']['@type'] ?? null);
        $this->assertSame('Organization', $ld['publisher']['@type'] ?? null);
        $this->assertSame('ImageObject', $ld['publisher']['logo']['@type'] ?? null);
        $this->assertNotEmpty($ld['publisher']['logo']['url'] ?? null);
        $this->assertNotEmpty($ld['datePublished'] ?? null);
        $this->assertNotEmpty($ld['dateModified'] ?? null);
    }

    public function test_og_image_absolut_stabil_dan_tanpa_parameter_amz(): void
    {
        $berita = $this->buatBerita([
            'gambar_utama' => 'https://cdn.contoh.test/berita/qa-seo.jpg',
        ]);

        $pertama = $this->isiMeta($this->kepala($this->get('/berita/' . $berita->slug)->assertOk()->getContent()), 'property', 'og:image');
        $kedua = $this->isiMeta($this->kepala($this->get('/berita/' . $berita->slug)->assertOk()->getContent()), 'property', 'og:image');

        $this->assertSame('https://cdn.contoh.test/berita/qa-seo.jpg', $pertama);
        $this->assertSame($pertama, $kedua, 'og:image harus identik antar-render');
        $this->assertStringStartsWith('https://', (string) $pertama);
        $this->assertStringNotContainsString('X-Amz-', (string) $pertama);
    }

    public function test_og_image_memakai_rute_publik_untuk_path_disk_upload(): void
    {
        $berita = $this->buatBerita(['gambar_utama' => 'berita/qa-seo-disk.jpg']);

        $ogImage = $this->isiMeta($this->kepala($this->get('/berita/' . $berita->slug)->assertOk()->getContent()), 'property', 'og:image');

        $this->assertSame(route('berita.gambar', ['slug' => $berita->slug]), $ogImage);
        $this->assertStringStartsWith('https://', (string) $ogImage, 'og:image wajib URL absolut');
        $this->assertStringNotContainsString('X-Amz-', (string) $ogImage, 'og:image tidak boleh pre-signed');
        $this->assertStringNotContainsString('temporaryUrl', (string) $ogImage);
    }

    public function test_deskripsi_diambil_dari_isi_artikel_bukan_ringkasan_pendek(): void
    {
        $berita = $this->buatBerita(['ringkasan' => 'FORMASPROV JABAR']);

        $head = $this->kepala($this->get('/berita/' . $berita->slug)->assertOk()->getContent());
        $deskripsi = (string) $this->isiMeta($head, 'name', 'description');

        $this->assertNotSame('FORMASPROV JABAR', $deskripsi, 'ringkasan 14 karakter tidak boleh jadi meta description');
        $this->assertStringStartsWith('Bupati Bandung melepas 1.150 pegiat KORMI', $deskripsi);
        $this->assertLessThanOrEqual(160, mb_strlen($deskripsi));
        $this->assertSame($deskripsi, $this->isiMeta($head, 'property', 'og:description'));
    }

    public function test_tanpa_cover_memakai_gambar_brand_bukan_unsplash(): void
    {
        $berita = $this->buatBerita(['gambar_utama' => '']);

        $head = $this->kepala($this->get('/berita/' . $berita->slug)->assertOk()->getContent());
        $ogImage = (string) $this->isiMeta($head, 'property', 'og:image');

        // Satu sumber fallback: config('seo.default_image') = og-default.jpg
        // (1200x630, ~41 KB). event-card-bg.jpg (2500x1250, ~1 MB) tidak lagi
        // dipakai sebagai og:image karena terlalu besar untuk share preview.
        $this->assertSame(asset((string) config('seo.default_image')), $ogImage);
        $this->assertStringContainsString('og-default.jpg', $ogImage);
        $this->assertStringNotContainsString('event-card-bg', $ogImage);
        $this->assertStringNotContainsString('unsplash', Str::lower($ogImage));
        $this->assertIsReadable(public_path((string) config('seo.default_image')), 'berkas brand harus ada');
    }

    /**
     * D5.1/D5.5: filter ekstensi hanya berlaku untuk path disk privat.
     * URL eksternal diteruskan apa adanya (termasuk tanpa ekstensi, seperti
     * images.unsplash.com/photo-…?ixlib=…), sementara path disk ber-ekstensi
     * non-raster jatuh ke null supaya meta memakai gambar brand.
     */
    public function test_gambar_seo_url_hanya_menyaring_ekstensi_path_disk(): void
    {
        $svg = $this->buatBerita(['gambar_utama' => 'berita/qa-seo-logo.svg']);
        $pdf = $this->buatBerita(['gambar_utama' => 'berita/qa-seo-dokumen.pdf']);
        $jpeg = $this->buatBerita(['gambar_utama' => 'berita/qa-seo-foto.WEBP']);
        $luarTanpaEkstensi = $this->buatBerita([
            'gambar_utama' => 'https://images.unsplash.com/photo-1517649763962-3c69d13a3345?ixlib=rb-4.0.3&w=1200',
        ]);

        $this->assertNull($svg->gambar_seo_url, 'sampul svg di disk harus jatuh ke gambar brand');
        $this->assertNull($pdf->gambar_seo_url, 'sampul pdf di disk harus jatuh ke gambar brand');
        $this->assertSame(route('berita.gambar', ['slug' => $jpeg->slug]), $jpeg->gambar_seo_url);

        $this->assertSame(
            'https://images.unsplash.com/photo-1517649763962-3c69d13a3345?ixlib=rb-4.0.3&w=1200',
            $luarTanpaEkstensi->gambar_seo_url,
            'URL eksternal tanpa ekstensi tidak boleh disaring'
        );

        // Dan benar-benar terpakai di halaman: og:image = sampul asli, bukan brand.
        $head = $this->kepala($this->get('/berita/' . $luarTanpaEkstensi->slug)->assertOk()->getContent());
        $this->assertSame('https://images.unsplash.com/photo-1517649763962-3c69d13a3345?ixlib=rb-4.0.3&w=1200', $this->isiMeta($head, 'property', 'og:image'));

        $headSvg = $this->kepala($this->get('/berita/' . $svg->slug)->assertOk()->getContent());
        $this->assertSame(asset((string) config('seo.default_image')), $this->isiMeta($headSvg, 'property', 'og:image'));
    }

    public function test_route_gambar_menyajikan_bytes_dari_disk_upload(): void
    {
        Storage::disk('minio')->put('berita/qa-seo-stream.jpg', 'bytes-jpeg-qa');

        $berita = $this->buatBerita(['gambar_utama' => 'berita/qa-seo-stream.jpg']);
        $dilihatAwal = $berita->jumlah_dilihat;

        $respons = $this->get('/berita/' . $berita->slug . '/gambar')->assertOk();

        $respons->assertHeader('Content-Type', 'image/jpeg');
        // Symfony menormalkan urutan direktif Cache-Control menjadi "max-age=..., public".
        $cacheControl = (string) $respons->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=86400', $cacheControl);
        $respons->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('bytes-jpeg-qa', $respons->streamedContent());

        $this->assertSame(
            $dilihatAwal,
            (int) DB::table('media_berita')->where('slug', $berita->slug)->value('jumlah_dilihat'),
            'rute gambar tidak boleh menaikkan jumlah_dilihat'
        );
    }

    /**
     * Cabang yang HARUS 404: tidak ada artikelnya sama sekali, bukan published,
     * atau path yang tidak boleh disajikan rute ini.
     */
    public function test_route_gambar_tetap_404_untuk_draft_softdeleted_slug_asing_dan_bukan_gambar(): void
    {
        $draft = $this->buatBerita([
            'slug' => 'qa-seo-draft',
            'status_publikasi' => 'draft',
            'gambar_utama' => 'berita/qa-seo-draft.jpg',
        ]);
        $this->get('/berita/' . $draft->slug . '/gambar')->assertNotFound();
        $this->get('/berita/' . $draft->slug)->assertNotFound();

        $arsip = $this->buatBerita([
            'slug' => 'qa-seo-arsip',
            'status_publikasi' => 'archived',
            'gambar_utama' => 'berita/qa-seo-arsip.jpg',
        ]);
        $this->get('/berita/' . $arsip->slug . '/gambar')->assertNotFound();

        $hapus = $this->buatBerita([
            'slug' => 'qa-seo-hapus',
            'gambar_utama' => 'berita/qa-seo-hapus.jpg',
        ]);
        DB::table('media_berita')->where('slug', 'qa-seo-hapus')->update(['dihapus_pada' => now()]);
        $this->get('/berita/' . $hapus->slug . '/gambar')->assertNotFound();

        $this->get('/berita/slug-yang-tidak-ada-qa/gambar')->assertNotFound();

        // Ekstensi non-gambar: rute tidak boleh jadi proxy dokumen/PDF bucket.
        $dokumen = $this->buatBerita([
            'slug' => 'qa-seo-pdf',
            'gambar_utama' => 'berita/qa-seo-dokumen.pdf',
        ]);
        Storage::disk('minio')->put('berita/qa-seo-dokumen.pdf', '%PDF-1.4 qa');
        $this->get('/berita/' . $dokumen->slug . '/gambar')->assertNotFound();

        // Path traversal tetap ditolak meski ekstensinya gambar.
        $jelajah = $this->buatBerita([
            'slug' => 'qa-seo-traversal',
            'gambar_utama' => 'berita/../../config/app.php',
        ]);
        $this->get('/berita/' . $jelajah->slug . '/gambar')->assertNotFound();
    }

    /**
     * Cabang yang HARUS jatuh ke gambar brand (D5.2): artikel published tanpa
     * sampul, objek hilang di bucket, atau stream gagal dibaca. Bukan 404 dan
     * bukan 500 — controller ini invokable, jadi method gambarBawaan() yang
     * tidak ada akan meledak sebagai Error: Call to undefined method.
     */
    public function test_route_gambar_fallback_brand_untuk_sampul_kosong_objek_hilang_dan_stream_gagal(): void
    {
        $brandUrl = asset((string) config('seo.default_image'));

        $tanpaSampul = $this->buatBerita(['slug' => 'qa-seo-fallback-kosong', 'gambar_utama' => '']);
        $responsKosong = $this->get('/berita/' . $tanpaSampul->slug . '/gambar');
        $responsKosong->assertRedirect($brandUrl);
        $this->assertStringContainsString(
            'max-age=300',
            (string) $responsKosong->headers->get('Cache-Control'),
            'fallback tidak boleh di-cache 24 jam: URL harus cepat beralih ke sampul asli'
        );

        $hilang = $this->buatBerita(['slug' => 'qa-seo-fallback-hilang', 'gambar_utama' => 'berita/qa-tidak-ada.jpg']);
        $this->get('/berita/' . $hilang->slug . '/gambar')->assertRedirect($brandUrl);

        // Objek "ada" tetapi readStream() gagal → cabang ketiga. Dibuktikan
        // lewat disk kustom yang hanya meng-overrida dua metode itu.
        $rusak = $this->buatBerita(['slug' => 'qa-seo-fallback-stream', 'gambar_utama' => 'berita/qa-rusak.jpg']);

        $this->app['filesystem']->extend('qa-rusak', function () {
            return new class extends \Illuminate\Filesystem\FilesystemAdapter {
                public function __construct()
                {
                    // sengaja tidak memanggil parent: hanya exists/readStream yang dipakai controller
                }

                public function exists($path)
                {
                    return true;
                }

                public function readStream($path)
                {
                    return false;
                }
            };
        });
        config([
            'filesystems.disks.qa-rusak' => ['driver' => 'qa-rusak'],
            'filesystems.upload' => 'qa-rusak',
        ]);

        $this->get('/berita/' . $rusak->slug . '/gambar')->assertRedirect($brandUrl);
    }

    public function test_route_gambar_redirect_url_eksternal(): void
    {
        $eksternal = $this->buatBerita([
            'slug' => 'qa-seo-eksternal',
            'gambar_utama' => 'https://cdn.contoh.test/berita/eksternal.jpg',
        ]);
        $this->get('/berita/' . $eksternal->slug . '/gambar')
            ->assertRedirect('https://cdn.contoh.test/berita/eksternal.jpg');
    }

    /**
     * D5.4: respons gambar publik ber-Cache-Control `public` tidak boleh
     * membawa cookie sesi/CSRF (laravel_session, XSRF-TOKEN).
     */
    public function test_route_gambar_tidak_menulis_cookie_sesi(): void
    {
        Storage::disk('minio')->put('berita/qa-seo-nocookie.jpg', 'bytes-jpeg-qa');
        $berita = $this->buatBerita([
            'slug' => 'qa-seo-nocookie',
            'gambar_utama' => 'berita/qa-seo-nocookie.jpg',
        ]);

        $respons = $this->get('/berita/' . $berita->slug . '/gambar')->assertOk();
        $respons->assertHeader('Content-Type', 'image/jpeg');

        $cookie = $respons->headers->get('Set-Cookie', '');
        $this->assertStringNotContainsString('laravel_session', (string) $cookie);
        $this->assertStringNotContainsString('XSRF-TOKEN', (string) $cookie);
        $this->assertSame([], $respons->headers->getCookies(), 'rute gambar tidak boleh menambah cookie');

        // Fallback brand juga tanpa cookie.
        $tanpaSampul = $this->buatBerita(['slug' => 'qa-seo-nocookie-brand', 'gambar_utama' => '']);
        $fallback = $this->get('/berita/' . $tanpaSampul->slug . '/gambar')->assertRedirect();
        $this->assertSame([], $fallback->headers->getCookies());
    }

    public function test_konten_artikel_tidak_bisa_memecah_tag_json_ld(): void
    {
        $jahat = 'Judul </script><script>alert(1)</script> QA';
        $berita = $this->buatBerita(['judul' => $jahat]);

        $html = $this->get('/berita/' . $berita->slug)->assertOk()->getContent();

        $this->assertStringNotContainsString('</script><script>', $html, 'konten tidak boleh keluar dari blok JSON-LD');
        $ld = $this->jsonLd($html);
        $this->assertStringContainsString('alert(1)', $ld['headline']);
    }
}
