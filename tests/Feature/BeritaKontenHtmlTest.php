<?php

namespace Tests\Feature;

use App\Livewire\Backend\Berita\BeritaForm;
use App\Livewire\Backend\Berita\BeritaKelola;
use App\Models\Content\Berita;
use App\Models\Core\Pengguna;
use App\Support\KontenBerita;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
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
 * Stage D menambah:
 *  8. Fixture semirip mungkin dengan data produksi (newline + inline tag):
 *     <p> terbentuk DAN <strong>/<em>/<a href> bertahan byte-per-byte.
 *     Ini persis regression blocker 9f984c3: deteksi tag INLINE membuat
 *     helper lama early-return sehingga naskah produksi tampil sebagai satu
 *     blok padat.
 *  9. D2: increment jumlah_dilihat tidak mengubah diperbarui_pada →
 *     article:modified_time & sitemap <lastmod> stabil antar-render.
 * 10. D3: simpan admin menulis RAW; hanya render yang memformat; API tidak berubah.
 * 11. D4: /kordik-kecamatan → 301 /koordinator-kecamatan.
 * 12. D6: halaman daftar di luar rentang → canonical basis + noindex,follow.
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

    /**
     * Naskah semirip mungkin dengan artikel produksi: plain text dengan baris
     * kosong sebagai pemisah paragraf, TETAPI sudah memakai tag inline dari
     * editor (<strong>, <em>, <a href>), plus entity &nbsp; dan teks yang
     * mirip tag ("5 < 10 & ...").
     */
    private function naskahProduksi(): string
    {
        return "Bupati Bandung melepas 1.150 pegiat KORMI Kabupaten Bandung pada acara jalan sehat bersama di "
            ."Lapangan Upakara, Minggu (8/12).\n\n"
            ."Dalam sambutannya bupati menegaskan bahwa <strong>olahraga masyarakat</strong> adalah investasi "
            ."kesehatan jangka panjang. Rasio partisipasi warga saat ini baru 5 < 10 persen & target FORKAB 2026 "
            ."harus digeber, ujar bupati.\n\n"
            ."Panitia menyiapkan bonus medali bagi atlet berprestasi. Rinciannya dibaca pada&nbsp;tautan "
            ."<em>resmi</em> <a href=\"https://kormibdg.id/program-kerja\">program kerja</a> "
            ."yang sudah dipublikasikan.";
    }

    public function test_fixture_semisal_produksi_menghasilkan_paragraf_tanpa_merusak_tag_inline(): void
    {
        $naskah = $this->naskahProduksi();
        $html = KontenBerita::keHtml($naskah);

        // (a) paragraf terbentuk — inilah blocker yang membuat body berita tampil
        //     sebagai satu blok padat di produksi.
        $this->assertGreaterThanOrEqual(2, substr_count($html, '<p>'), 'naskah produksi harus dipecah menjadi beberapa <p>');
        $this->assertSame(3, substr_count($html, '<p>'));
        $this->assertStringStartsWith("<p>Bupati Bandung", $html);

        // (b) tag inline bertahan byte-per-byte.
        $this->assertStringContainsString('<strong>olahraga masyarakat</strong>', $html);
        $this->assertStringContainsString('<em>resmi</em>', $html);
        $this->assertStringContainsString('<a href="https://kormibdg.id/program-kerja">program kerja</a>', $html);

        // (c) teks yang mirip tag ter-escape aman, entity valid tidak dobel.
        $this->assertStringContainsString('5 &lt; 10 persen &amp; target', $html);
        $this->assertStringNotContainsString('5 < 10', $html, 'tanda < liar harus menjadi &lt;');
        $this->assertStringContainsString('dibaca pada&nbsp;tautan', $html);
        $this->assertStringNotContainsString('&amp;nbsp;', $html, '&nbsp; tidak boleh menjadi &amp;nbsp;');

        // (d) idempoten: hasil format dikembalikan apa adanya (sudah ada tag blok).
        $this->assertSame($html, KontenBerita::keHtml($html));

        // (d2) CRLF dinormalkan ke hasil yang sama persis dengan LF.
        $this->assertSame($html, KontenBerita::keHtml(str_replace("\n", "\r\n", $naskah)));
    }

    public function test_fixture_semisal_produksi_terformat_di_halaman_desktop_dan_mobile(): void
    {
        $baris = $this->buatBerita([
            'slug' => 'qa-konten-prod-' . Str::lower(Str::random(6)),
            'isi_konten' => $this->naskahProduksi(),
        ]);

        $desktop = $this->get(route('berita.detail', $baris['slug']))->assertOk()->getContent();
        $isiDesktop = $this->isiArtikelDesktop($desktop);

        $this->assertGreaterThanOrEqual(2, substr_count($isiDesktop, '<p>'));
        $this->assertStringContainsString('<strong>olahraga masyarakat</strong>', $isiDesktop);
        $this->assertStringContainsString('<em>resmi</em>', $isiDesktop);
        $this->assertStringContainsString('<a href="https://kormibdg.id/program-kerja">program kerja</a>', $isiDesktop);
        $this->assertStringContainsString('5 &lt; 10 persen &amp; target', $isiDesktop);
        $this->assertStringNotContainsString('&amp;nbsp;', $isiDesktop);
        $this->assertStringNotContainsString("\n\n", trim($isiDesktop), 'newline ganda tidak boleh lolos ke HTML');

        $mobile = $this->get(route('mobile.berita.detail', $baris['slug']))->assertOk()->getContent();
        $isiMobile = $this->isiArtikelMobile($mobile);

        $this->assertGreaterThanOrEqual(2, substr_count($isiMobile, '<p>'));
        $this->assertStringContainsString('<strong>olahraga masyarakat</strong>', $isiMobile);
        $this->assertStringContainsString('<a href="https://kormibdg.id/program-kerja">program kerja</a>', $isiMobile);
        $this->assertStringContainsString('5 &lt; 10 persen &amp; target', $isiMobile);
    }

    /**
     * D2 — `increment('jumlah_dilihat')` tidak boleh menyentuh timestamp.
     *
     * Builder Eloquent menambahkan kolom updated_at pada increment() kecuali
     * pemanggilnya membungkusnya dengan Model::withoutTimestamps(). Sebelum
     * perbaikan, setiap kunjungan menggeser diperbarui_pada (QA mencatat
     * 11:02:09 → 11:02:18 tanpa perubahan isi), sehingga article:modified_time
     * dan <lastmod> sitemap berubah tiap render — sinyal palsu ke Google bahwa
     * artikel selalu diperbarui.
     */
    public function test_membaca_halaman_tidak_menggeser_timestamp_dan_tetap_menaikkan_penghitung(): void
    {
        $stabil = now()->subDays(9)->startOfSecond();
        $baris = $this->buatBerita([
            'slug' => 'qa-konten-d2-' . Str::lower(Str::random(6)),
            'diperbarui_pada' => $stabil,
            'dibuat_pada' => $stabil->copy()->subDays(2),
            'jumlah_dilihat' => 7,
            'isi_konten' => $this->naskahProduksi(),
        ]);

        $headPertama = $this->get(route('berita.detail', $baris['slug']))->assertOk()->getContent();
        $headKedua = $this->get(route('berita.detail', $baris['slug']))->assertOk()->getContent();

        $modifiedPertama = $this->meta($headPertama, 'property', 'article:modified_time');
        $modifiedKedua = $this->meta($headKedua, 'property', 'article:modified_time');

        $this->assertNotNull($modifiedPertama);
        $this->assertSame($modifiedPertama, $modifiedKedua, 'article:modified_time wajib identik setelah 2 render');
        $this->assertSame(
            $stabil->toIso8601String(),
            $modifiedPertama,
            'modified_time harus tetap waktu perubahan konten, bukan waktu kunjungan'
        );

        $tersimpan = DB::table('media_berita')->where('slug', $baris['slug'])->first();

        $this->assertSame(
            $stabil->format('Y-m-d H:i:s'),
            (string) $tersimpan->diperbarui_pada,
            'diperbarui_pada tidak boleh berubah hanya karena artikel dibaca'
        );
        $this->assertSame(
            $stabil->copy()->subDays(2)->format('Y-m-d H:i:s'),
            (string) $tersimpan->dibuat_pada,
            'dibuat_pada tidak boleh berubah'
        );
        $this->assertSame(9, (int) $tersimpan->jumlah_dilihat, 'penghitung dilihat tetap naik 2 kunjungan');

        // Penghitung yang tampil di halaman ikut sinkron (increment lewat query
        // builder tidak menyinkronkan atribut model di memori).
        $this->assertStringContainsString('9x dibaca', $headKedua);

        // <lastmod> sitemap stabil antar-render.
        $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
        preg_match('#<url>(?:(?!</url>).)*' . preg_quote(route('berita.detail', $baris['slug']), '#') . '.{0,400}?</url>#s', $sitemap, $cocok);
        $this->assertNotEmpty($cocok, 'artikel uji harus muncul di sitemap');
        $this->assertStringContainsString(
            $stabil->toAtomString(),
            $cocok[0],
            'sitemap <lastmod> harus memakai diperbarui_pada yang tidak bergeser'
        );
    }

    /**
     * D3 — normalisasi hanya terjadi di sisi render.
     *
     * Kolom isi_konten di database dan respons /api/v1/berita/{slug} harus tetap
     * RAW seperti yang diketik admin; kalau simpan mengubahnya menjadi <p>, API
     * mobile dan konsumen lain ikut berubah tanpa diminta.
     */
    public function test_simpan_admin_menyimpan_naskah_raw_dan_api_tidak_berubah(): void
    {
        $admin = Pengguna::query()->where('email', 'admin@kormibdg.id')->first()
            ?? Pengguna::query()->where('email', 'superadmin@kormibdg.id')->first()
            ?? Pengguna::query()->firstOrFail();
        $this->actingAs($admin);

        $naskah = $this->naskahProduksi();
        $slug = 'qa-konten-d3-' . Str::lower(Str::random(6));

        // Alur EDIT (bukan buat baru): berita baru memaksa uploadGambar, sedangkan
        // yang ingin dibuktikan di sini adalah kolom isi_konten yang ditulis simpan().
        $baris = $this->buatBerita([
            'slug' => $slug,
            'isi_konten' => 'Isi awal QA D3 dengan panjang lebih dari sepuluh karakter.',
            'gambar_utama' => 'berita/qa-d3-lama.jpg',
            'penulis_id' => $admin->id,
        ]);

        Livewire::test(BeritaForm::class, ['id' => $baris['id']])
            ->set('isi_konten', $naskah)
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertRedirect(route('admin.berita'));

        $tersimpan = (string) DB::table('media_berita')->where('slug', $slug)->value('isi_konten');

        $this->assertSame($naskah, $tersimpan, 'DB harus menyimpan naskah persis seperti diketik admin');
        $this->assertStringNotContainsString('<p>', $tersimpan, 'simpan tidak boleh menyuntik tag blok');
        $this->assertStringContainsString("\n\n", $tersimpan, 'newline ganda harus bertahan di DB');
        $this->assertStringContainsString('5 < 10 persen & target', $tersimpan, 'teks liar tidak boleh di-escape saat simpan');

        $api = $this->getJson('/api/v1/berita/' . $slug)->assertOk()->json('data.isi_konten');
        $this->assertSame($naskah, $api, 'API mobile wajib menerima RAW yang sama');
        $this->assertStringNotContainsString('<p>', (string) $api, 'API tidak boleh menerima hasil format');

        // Halaman publik tetap terformat.
        $isiDesktop = $this->isiArtikelDesktop($this->get(route('berita.detail', $slug))->assertOk()->getContent());
        $this->assertGreaterThanOrEqual(2, substr_count($isiDesktop, '<p>'));
        $this->assertStringContainsString('<strong>olahraga masyarakat</strong>', $isiDesktop);
    }

    /**
     * Pratinjau admin harus memakai format yang sama dengan halaman publik.
     *
     * `{!! $isi_konten !!}` mencetak naskah mentah: newline runtuh karena
     * whitespace collapsing, jadi admin melihat satu blok padat dan mengira
     * Enter-nya tidak tersimpan. Modal pratinjau lebih parah lagi karena
     * meng-escape naskah sehingga <strong> tampil sebagai teks.
     */
    public function test_pratinjau_editor_admin_memakai_format_paragraf(): void
    {
        $admin = Pengguna::query()->where('email', 'admin@kormibdg.id')->first()
            ?? Pengguna::query()->firstOrFail();
        $this->actingAs($admin);

        $baris = $this->buatBerita([
            'slug' => 'qa-pratinjau-form-' . Str::lower(Str::random(6)),
            'isi_konten' => $this->naskahProduksi(),
        ]);

        $html = Livewire::test(BeritaForm::class, ['id' => $baris['id']])->html();

        if (! preg_match('#<!-- Rendered HTML Live Article Content -->(.*?)</div>#s', $html, $cocok)) {
            $this->fail('Blok pratinjau naskah tidak ditemukan pada berita-form');
        }
        $pratinjau = $cocok[1];

        $this->assertStringContainsString('naskah-berita', $pratinjau, 'pratinjau butuh kelas tipografi naskah');
        $this->assertSame(
            3,
            substr_count($pratinjau, '<p>'),
            'pratinjau harus mencetak satu <p> per baris kosong, bukan naskah mentah'
        );
        $this->assertStringContainsString('<p>Bupati Bandung melepas 1.150 pegiat', $pratinjau);
        $this->assertStringContainsString('<p>Dalam sambutannya bupati', $pratinjau);
        $this->assertStringContainsString('<p>Panitia menyiapkan bonus medali', $pratinjau);
        $this->assertStringContainsString('<strong>olahraga masyarakat</strong>', $pratinjau);
    }

    public function test_modal_pratinjau_kelola_merender_paragraf_bukan_teks_ter_escape(): void
    {
        $admin = Pengguna::query()->where('email', 'admin@kormibdg.id')->first()
            ?? Pengguna::query()->firstOrFail();
        $this->actingAs($admin);

        $baris = $this->buatBerita([
            'slug' => 'qa-pratinjau-kelola-' . Str::lower(Str::random(6)),
            'isi_konten' => $this->naskahProduksi(),
        ]);

        $html = Livewire::test(BeritaKelola::class)
            ->call('bukaModalPratinjau', $baris['id'])
            ->html();

        $this->assertStringContainsString('<p>Bupati Bandung melepas 1.150 pegiat', $html);
        $this->assertStringContainsString('<strong>olahraga masyarakat</strong>', $html);
        $this->assertStringNotContainsString(
            '&lt;strong&gt;olahraga masyarakat&lt;/strong&gt;',
            $html,
            'tag inline tidak boleh ditampilkan sebagai teks'
        );
        $this->assertStringContainsString('class="naskah-berita', $html);
    }

    /** D4 — alias lama yang sudah beredar di menu/produksi tidak boleh 404. */
    public function test_alias_lama_kordik_kecamatan_redirect_permanen(): void
    {
        $this->get('/kordik-kecamatan')
            ->assertStatus(301)
            ->assertRedirect('/koordinator-kecamatan');

        // Rute kanoniknya tetap hidup (redirect tidak boleh menimpanya).
        $this->get('/koordinator-kecamatan')->assertOk();
    }

    /** D6 — halaman daftar di luar rentang: canonical ke basis + noindex,follow. */
    public function test_paginasi_di_luar_rentang_canonical_ke_basis_dan_noindex(): void
    {
        $acuan = DB::table('media_berita')->orderBy('id')->first();
        $this->assertNotNull($acuan);

        // Pastikan daftar punya < 999 halaman (relitasnya puluhan).
        $respons = $this->get('/berita?page=999')->assertOk();
        $html = $respons->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="' . route('berita') . '">', $html);
        $this->assertStringContainsString('noindex,follow', (string) $this->meta($html, 'name', 'robots'));
        $this->assertStringNotContainsString('rel="next"', $html);
        $this->assertStringNotContainsString('Halaman 999', $html, 'judul tidak boleh mengklaim halaman kosong');

        // Halaman 1 biasa tetap indexable dan self-canonical.
        $normal = $this->get('/berita')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="' . route('berita') . '">', $normal);
        $this->assertStringContainsString('index,follow', (string) $this->meta($normal, 'name', 'robots'));
        $this->assertStringNotContainsString('noindex', (string) $this->meta($normal, 'name', 'robots'));

        // Versi kategori: halaman lewat rentang menunjuk basis KATEGORI (bukan
        // daftar umum), supaya sinyal deret kategori tidak tercampur.
        $slugKategori = DB::table('media_berita')
            ->join('media_kategori_berita', 'media_kategori_berita.id', '=', 'media_berita.kategori_id')
            ->where('media_berita.status_publikasi', 'published')
            ->whereNull('media_berita.dihapus_pada')
            ->value('media_kategori_berita.slug');

        if ($slugKategori) {
            $lewat = $this->get('/berita?kategori=' . $slugKategori . '&page=999')->assertOk()->getContent();
            $this->assertStringContainsString(
                '<link rel="canonical" href="' . route('berita') . '?kategori=' . $slugKategori . '">',
                $lewat
            );
            $this->assertStringContainsString('noindex,follow', (string) $this->meta($lewat, 'name', 'robots'));
        }

        // canonical halaman valid tetap menunjuk dirinya sendiri.
        $halamanDua = $this->get('/berita?page=2');
        if ($halamanDua->isOk()) {
            $body = $halamanDua->getContent();
            if (! str_contains((string) $this->meta($body, 'name', 'robots'), 'noindex')) {
                $this->assertStringContainsString('?page=2', $body);
            }
        }
    }
}
