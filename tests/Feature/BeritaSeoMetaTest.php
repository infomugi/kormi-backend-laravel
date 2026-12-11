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
 *  4. Tanpa cover → gambar brand statis, bukan URL Unsplash generik.
 *  5. Rute gambar: hanya artikel published, 404 untuk draft/objek hilang,
 *     redirect untuk URL eksternal, dan tidak menaikkan jumlah_dilihat.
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

        $this->assertSame(asset('assets/image/event-card-bg.jpg'), $ogImage);
        $this->assertStringNotContainsString('unsplash', Str::lower($ogImage));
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

    public function test_route_gambar_404_untuk_draft_dan_objek_hilang_serta_redirect_eksternal(): void
    {
        $draft = $this->buatBerita([
            'slug' => 'qa-seo-draft',
            'status_publikasi' => 'draft',
            'gambar_utama' => 'berita/qa-seo-draft.jpg',
        ]);
        $this->get('/berita/' . $draft->slug . '/gambar')->assertNotFound();
        $this->get('/berita/' . $draft->slug)->assertNotFound();

        $hilang = $this->buatBerita(['slug' => 'qa-seo-hilang', 'gambar_utama' => 'berita/qa-tidak-ada.jpg']);
        $this->get('/berita/' . $hilang->slug . '/gambar')->assertNotFound();

        $eksternal = $this->buatBerita([
            'slug' => 'qa-seo-eksternal',
            'gambar_utama' => 'https://cdn.contoh.test/berita/eksternal.jpg',
        ]);
        $this->get('/berita/' . $eksternal->slug . '/gambar')
            ->assertRedirect('https://cdn.contoh.test/berita/eksternal.jpg');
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
