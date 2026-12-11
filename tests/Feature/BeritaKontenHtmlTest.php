<?php

namespace Tests\Feature;

use App\Models\Content\Berita;
use App\Support\KontenBerita;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Stage C — keterbacaan isi berita (desktop + mobile).
 *
 * Kontrak yang dijaga:
 *  1. Plain text dengan baris kosong menjadi beberapa <p>, newline tunggal <br>.
 *  2. Konten HTML lama dikembalikan byte-identik (inline tag tidak rusak).
 *  3. Konversi idempoten dan tidak membuat <p> kosong.
 *  4. Teks tanpa newline tetap terbaca sebagai satu paragraf.
 *  5. Halaman detail desktop & mobile merender hasil format, bukan raw newline.
 *  6. Pull-quote hanya muncul untuk ringkasan yang layak (>= 50 karakter).
 *  7. Kontrak SEO Stage A/B tidak berubah: meta description tetap teks bersih
 *     dari isi RAW, canonical tetap benar.
 *
 * Fixture dibuat sendiri: data dev nyata tidak memiliki baris ber-newline.
 */
class BeritaKontenHtmlTest extends TestCase
{
    use DatabaseTransactions;

    private function buatBerita(array $atribut = []): array
    {
        $acuan = DB::table('media_berita')->orderBy('id')->first();
        $this->assertNotNull($acuan, 'media_berita kosong total; butuh acuan kategori_id/penulis_id');

        $slug = $atribut['slug'] ?? 'qa-konten-' . Str::lower(Str::random(10));

        $baris = array_merge([
            'id' => (string) Str::uuid(),
            'kategori_id' => $acuan->kategori_id,
            'penulis_id' => $acuan->penulis_id,
            'judul' => 'QA Konten ' . $slug,
            'slug' => $slug,
            'ringkasan' => 'FORMASPROV QA',
            'isi_konten' => "Paragraf pertama fixture QA dengan kalimat pembuka.\n\n"
                . "Paragraf kedua berisi angka 5 < 10 & tanda kutip.\n"
                . 'Baris lanjutan paragraf kedua.',
            'gambar_utama' => '',
            'keterangan_gambar' => null,
            'status_publikasi' => 'published',
            'tanggal_publikasi' => now()->subDay(),
            'dibuat_pada' => now()->subDay(),
            'diperbarui_pada' => now(),
        ], $atribut);

        DB::table('media_berita')->insert($baris);

        return $baris;
    }

    private function isiArtikelDesktop(string $html): string
    {
        if (! preg_match('#<article class="artikel-berita[^"]*">(.*?)</article>#s', $html, $cocok)) {
            $this->fail('Blok <article class="artikel-berita"> tidak ditemukan');
        }

        return $cocok[1];
    }

    private function isiArtikelMobile(string $html): string
    {
        if (! preg_match('#<div class="kd-article">(.*?)</div>#s', $html, $cocok)) {
            $this->fail('Blok <div class="kd-article"> tidak ditemukan');
        }

        return $cocok[1];
    }

    private function meta(string $html, string $atribut, string $kunci): ?string
    {
        $pola = '#<meta\s+' . preg_quote($atribut, '#') . '="' . preg_quote($kunci, '#') . '"\s+content="([^"]*)"#i';

        return preg_match($pola, $html, $cocok) === 1
            ? html_entity_decode($cocok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : null;
    }

    public function test_plain_text_dipecah_per_paragraf_dan_newline_tunggal_jadi_br(): void
    {
        $html = KontenBerita::keHtml(
            "Paragraf satu.\n\nParagraf dua & tiga.\nBaris keempat."
        );

        $this->assertSame(2, substr_count($html, '<p>'));
        $this->assertStringContainsString('<p>Paragraf satu.</p>', $html);
        $this->assertStringContainsString('Paragraf dua &amp; tiga.<br>Baris keempat.', $html);
        $this->assertSame(1, substr_count($html, '<br>'));
    }

    public function test_konten_html_existing_dikembalikan_byte_identik(): void
    {
        $html = "<p class=\"x\">Teks <b>tebal</b> & <a href=\"/tujuan\">tautan</a></p>\r\n"
            . '<img src="/gambar.jpg" alt="contoh" />'
            . "\n<div data-x='1'><em>miring</em></div>";

        $this->assertSame($html, KontenBerita::keHtml($html));
    }

    public function test_konversi_idempoten_dan_tanpa_paragraf_kosong(): void
    {
        foreach (['Satu baris tanpa newline.', "Satu.\n\nDua.", '<p>Sudah HTML</p>'] as $contoh) {
            $sekali = KontenBerita::keHtml($contoh);

            $this->assertSame($sekali, KontenBerita::keHtml($sekali), 'konversi kedua harus byte-identik');
        }

        $this->assertSame('', KontenBerita::keHtml(null));
        $this->assertSame('', KontenBerita::keHtml(''));
        $this->assertSame("  \n ", KontenBerita::keHtml("  \n "));
        $this->assertStringNotContainsString('<p></p>', KontenBerita::keHtml("A\n\n\n\nB"));
    }

    public function test_tanpa_newline_tetap_satu_paragraf_terbaca(): void
    {
        $html = KontenBerita::keHtml('Satu kalimat utuh tanpa pemisah baris.');

        $this->assertSame(1, substr_count($html, '<p>'));
        $this->assertStringContainsString('Satu kalimat utuh tanpa pemisah baris.', $html);
    }

    public function test_detail_desktop_mobile_merender_paragraf_dan_tanpa_pull_quote_pendek(): void
    {
        $baris = $this->buatBerita();

        $desktop = $this->get(route('berita.detail', $baris['slug']))->assertOk()->getContent();
        $isiDesktop = $this->isiArtikelDesktop($desktop);

        $this->assertSame(2, substr_count($isiDesktop, '<p>'));
        $this->assertStringContainsString('Paragraf pertama fixture QA', $isiDesktop);
        $this->assertStringContainsString('5 &lt; 10 &amp; tanda kutip', $isiDesktop);
        $this->assertStringContainsString('Baris lanjutan paragraf kedua.', $isiDesktop);
        $this->assertStringNotContainsString('FORMASPROV QA', $desktop, 'ringkasan 13 karakter tidak boleh tampil sebagai pull-quote');

        $mobile = $this->get(route('mobile.berita.detail', $baris['slug']))->assertOk()->getContent();
        $isiMobile = $this->isiArtikelMobile($mobile);

        $this->assertSame(2, substr_count($isiMobile, '<p>'));
        $this->assertStringContainsString('Paragraf pertama fixture QA', $isiMobile);
        $this->assertStringContainsString('5 &lt; 10 &amp; tanda kutip', $isiMobile);
        $this->assertStringNotContainsString('kd-article-lead', $mobile);
    }

    public function test_pull_quote_hanya_untuk_ringkasan_layak(): void
    {
        $panjang = 'Ringkasan panjang yang layak tampil sebagai kutipan pembuka artikel berita KORMI Kabupaten Bandung.';
        $this->assertGreaterThanOrEqual(50, mb_strlen($panjang));

        $baris = $this->buatBerita([
            'slug' => 'qa-konten-lead-' . Str::lower(Str::random(6)),
            'ringkasan' => $panjang,
        ]);

        $desktop = $this->get(route('berita.detail', $baris['slug']))->assertOk()->getContent();
        $this->assertStringContainsString($panjang, $desktop);
        $this->assertStringContainsString('border-l-4 border-emerald-500', $desktop);

        $mobile = $this->get(route('mobile.berita.detail', $baris['slug']))->assertOk()->getContent();
        $this->assertStringContainsString('kd-article-lead', $mobile);
        $this->assertStringContainsString($panjang, $mobile);
    }

    public function test_seo_regresi_tetap_teks_bersih_dan_canonical_benar(): void
    {
        $baris = $this->buatBerita([
            'slug' => 'qa-konten-seo-' . Str::lower(Str::random(6)),
        ]);

        $desktop = $this->get(route('berita.detail', $baris['slug']))->assertOk()->getContent();
        $deskripsi = $this->meta($desktop, 'name', 'description');
        $ogDeskripsi = $this->meta($desktop, 'property', 'og:description');

        $this->assertNotNull($deskripsi);
        $this->assertSame($deskripsi, $ogDeskripsi);
        $this->assertLessThanOrEqual(160, mb_strlen($deskripsi));
        $this->assertStringNotContainsString('<p', $deskripsi);
        $this->assertStringNotContainsString('<br', $deskripsi, 'meta description tidak boleh memuat markup hasil format');
        $this->assertStringContainsString('Paragraf pertama fixture QA', $deskripsi);

        $this->assertStringContainsString(
            '<link rel="canonical" href="' . route('berita.detail', $baris['slug']) . '">',
            $desktop
        );
    }
}
