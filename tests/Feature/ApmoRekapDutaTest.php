<?php

namespace Tests\Feature;

use App\Livewire\Backend\Kormi\Apmo\ApmoSurveiWilayah;
use App\Models\Core\Pengguna;
use App\Models\Core\Peran;
use App\Models\Kormi\DutaOlahraga;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Tab "Rekap Duta" pada halaman monitoring APMO per wilayah.
 *
 * Yang dikunci di sini: aturan hitung duta (WAJIB disetujui DAN aktif, kedua kakinya), angka
 * KPI yang tidak boleh berselisih dengan baris tabel, saringan "tanpa duta"/"duta ganda",
 * pencarian nama desa maupun kecamatan, validasi query string saat mount, rendering >2 duta,
 * serta dua pagar keamanan: tab duta tidak dapat diekspor dan PII duta tidak pernah ke DOM.
 *
 * Assertion sengaja tidak memakai assertSee global untuk label seperti "Tanpa duta"/"1 duta":
 * data demo DB dev sudah memuat label itu, sehingga assertSee global tidak membuktikan fixture
 * uji. Baris tabel diperiksa satu per satu lewat barisTabel().
 */
class ApmoRekapDutaTest extends TestCase
{
    use DatabaseTransactions;

    protected Pengguna $superAdmin;

    protected Kecamatan $kecamatan;

    protected DesaKelurahan $desaTanpaDuta;

    protected DesaKelurahan $desaSatuDuta;

    protected DesaKelurahan $desaDutaGanda;

    protected function setUp(): void
    {
        parent::setUp();

        $peranSuper = Peran::firstOrCreate(
            ['slug' => 'super-admin'],
            ['nama_peran' => 'Super Administrator', 'deskripsi' => 'Akses penuh sistem']
        );

        $this->superAdmin = Pengguna::create([
            'peran_id' => $peranSuper->id,
            'nama_lengkap' => 'Super Uji Rekap Duta',
            'email' => 'uji.rekap.duta.'.uniqid().'@contoh.id',
            'kata_sandi' => 'rahasia-uji-123',
            'status_aktif' => true,
        ]);

        $this->kecamatan = $this->buatKecamatan('Kecamatan Uji Duta');

        $this->desaTanpaDuta = $this->buatDesa('Desa Tanpa Duta Uji');
        $this->desaSatuDuta = $this->buatDesa('Desa Satu Duta Uji');
        $this->desaDutaGanda = $this->buatDesa('Desa Duta Ganda Uji');
    }

    private function buatKecamatan(string $nama): Kecamatan
    {
        return Kecamatan::create([
            'nama_kecamatan' => $nama.' '.Str::random(4),
            'slug' => 'kecamatan-uji-duta-'.Str::lower(Str::random(6)),
        ]);
    }

    private function buatDesa(string $nama): DesaKelurahan
    {
        return $this->buatDesaDi($this->kecamatan, $nama);
    }

    private function buatDesaDi(Kecamatan $kecamatan, string $nama): DesaKelurahan
    {
        return DesaKelurahan::create([
            'kecamatan_id' => $kecamatan->id,
            'nama_desa_kelurahan' => $nama.' '.Str::random(4),
            'slug' => Str::slug($nama).'-'.Str::lower(Str::random(6)),
            'jenis' => 'desa',
        ]);
    }

    /**
     * @param  array<string, mixed>  $tambahan  kolom tambahan (mis. PII) yang ikut diisi
     */
    private function buatDuta(
        DesaKelurahan $desa,
        string $nama,
        string $status = DutaOlahraga::STATUS_DISETUJUI,
        bool $aktif = true,
        array $tambahan = []
    ): DutaOlahraga {
        return DutaOlahraga::create($tambahan + [
            'kecamatan_id' => $desa->kecamatan_id,
            'desa_kelurahan_id' => $desa->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'tahun_pemilihan' => 2026,
            'kategori_duta' => 'Duta Olahraga Masyarakat',
            'status_aktif' => $aktif,
            'status_unggulan' => false,
            'status_pendaftaran' => $status,
        ]);
    }

    /**
     * Potongan HTML satu baris tabel duta yang memuat penanda unik (nama desa/duta fixture).
     * Dipakai supaya badge/angka diperiksa pada baris yang benar, bukan di seluruh halaman yang
     * juga memuat 280 desa demo.
     */
    private function barisTabel(string $html, string $penanda): string
    {
        foreach (preg_split('/<tr\b/', $html) as $potongan) {
            if (! str_contains($potongan, $penanda)) {
                continue;
            }

            $akhir = strpos($potongan, '</tr>');

            if ($akhir !== false) {
                return substr($potongan, 0, $akhir);
            }
        }

        $this->fail('Baris tabel dengan penanda "'.$penanda.'" tidak ditemukan di HTML.');
    }

    /** Nilai <h3> milik kartu ringkasan dengan judul tertentu. */
    private function nilaiKartu(string $html, string $judul): string
    {
        $awal = strpos($html, $judul);

        $this->assertNotFalse($awal, 'Kartu ringkasan "'.$judul.'" tidak ditemukan di HTML.');

        preg_match('/<h3[^>]*>([^<]*)<\/h3>/', substr($html, $awal), $cocok);

        $this->assertArrayHasKey(1, $cocok, 'Nilai kartu "'.$judul.'" tidak dapat dibaca.');

        return trim($cocok[1]);
    }

    public function test_tab_rekap_duta_menampilkan_jumlah_dan_nama_duta(): void
    {
        $this->actingAs($this->superAdmin);

        $this->buatDuta($this->desaSatuDuta, 'Duta Tunggal Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta Ganda Satu Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta Ganda Dua Uji');

        // Pendaftar yang belum disetujui dan duta nonaktif tidak boleh dihitung.
        $this->buatDuta($this->desaTanpaDuta, 'Duta Menunggu Uji', DutaOlahraga::STATUS_MENUNGGU, false);
        $this->buatDuta($this->desaTanpaDuta, 'Duta Nonaktif Uji', DutaOlahraga::STATUS_DISETUJUI, false);

        $komponen = Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->assertSet('tab', 'duta')
            ->assertSet('statusDuta', 'semua')
            ->assertSee('Rekap Duta');

        $html = $komponen->html();
        $baris = collect($komponen->viewData('baris'))->keyBy('id');
        $ringkasan = $komponen->viewData('ringkasan');

        // Seluruh desa master dirender (tanpa pagination) dan ketiga desa fixture ikut di dalamnya.
        $this->assertCount($ringkasan['desaTotal'], $baris->all());

        foreach ([$this->desaTanpaDuta, $this->desaSatuDuta, $this->desaDutaGanda] as $desa) {
            $this->assertTrue($baris->has($desa->id), 'Desa fixture '.$desa->nama_desa_kelurahan.' tidak dirender.');
        }

        // Badge diperiksa pada baris milik desa fixture, bukan pada seluruh halaman.
        $barisTanpa = $this->barisTabel($html, $this->desaTanpaDuta->nama_desa_kelurahan);
        $this->assertStringContainsString('Tanpa duta', $barisTanpa);
        $this->assertStringNotContainsString('1 duta', $barisTanpa);
        $this->assertStringNotContainsString('Duta ganda', $barisTanpa);

        $barisSatu = $this->barisTabel($html, $this->desaSatuDuta->nama_desa_kelurahan);
        $this->assertStringContainsString('1 duta', $barisSatu);
        $this->assertStringContainsString('Duta Tunggal Uji', $barisSatu);
        $this->assertStringNotContainsString('Tanpa duta', $barisSatu);
        $this->assertStringNotContainsString('Duta ganda', $barisSatu);

        $barisGanda = $this->barisTabel($html, $this->desaDutaGanda->nama_desa_kelurahan);
        $this->assertStringContainsString('Duta ganda (2)', $barisGanda);
        $this->assertStringContainsString('Duta Ganda Satu Uji', $barisGanda);
        $this->assertStringContainsString('Duta Ganda Dua Uji', $barisGanda);
        $this->assertStringNotContainsString('1 duta', $barisGanda);

        // Nama duta yang belum disetujui/nonaktif tidak pernah tampil.
        $komponen->assertDontSee('Duta Menunggu Uji')->assertDontSee('Duta Nonaktif Uji');
    }

    public function test_saringan_tanpa_duta_hanya_menampilkan_desa_tanpa_duta_aktif(): void
    {
        $this->actingAs($this->superAdmin);

        $this->buatDuta($this->desaSatuDuta, 'Duta Tunggal Saring Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta Ganda Saring Uji');

        $komponen = Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->call('pilihStatusDuta', 'tanpa')
            ->assertSet('statusDuta', 'tanpa')
            ->assertSee($this->desaTanpaDuta->nama_desa_kelurahan)
            ->assertDontSee($this->desaSatuDuta->nama_desa_kelurahan)
            ->assertDontSee($this->desaDutaGanda->nama_desa_kelurahan);

        $baris = $komponen->viewData('baris');
        $ringkasan = $komponen->viewData('ringkasan');

        // Jumlah baris saringan == kartu KPI, dan tidak satu pun baris berisi duta.
        $this->assertCount($ringkasan['desaTanpaDuta'], $baris);

        foreach ($baris as $item) {
            $this->assertSame(0, (int) $item['jumlah_duta'], 'Saringan "tanpa" memuat desa yang punya duta.');
        }
    }

    public function test_saringan_duta_ganda_hanya_menampilkan_desa_lebih_dari_satu_duta(): void
    {
        $this->actingAs($this->superAdmin);

        $this->buatDuta($this->desaSatuDuta, 'Duta Tunggal Ganda Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta Ganda A Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta Ganda B Uji');

        $komponen = Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->call('pilihStatusDuta', 'ganda')
            ->assertSet('statusDuta', 'ganda')
            ->assertSee($this->desaDutaGanda->nama_desa_kelurahan)
            ->assertDontSee($this->desaSatuDuta->nama_desa_kelurahan)
            ->assertDontSee($this->desaTanpaDuta->nama_desa_kelurahan);

        $baris = $komponen->viewData('baris');
        $ringkasan = $komponen->viewData('ringkasan');

        $this->assertCount($ringkasan['desaDutaGanda'], $baris);

        foreach ($baris as $item) {
            $this->assertGreaterThan(1, (int) $item['jumlah_duta'], 'Saringan "ganda" memuat desa <= 1 duta.');
        }
    }

    public function test_pencarian_pada_tab_duta_mencari_desa_dan_kecamatan(): void
    {
        $this->actingAs($this->superAdmin);

        $this->buatDuta($this->desaSatuDuta, 'Duta Cari Uji');

        // Desa di kecamatan lain dengan nama acak: hanya bisa tersaring lewat cabang wilayah.
        $kecamatanLain = $this->buatKecamatan('Kecamatan Lain Uji');
        $desaLain = $this->buatDesaDi($kecamatanLain, 'Desa Kecamatan Lain Uji');

        // (a) Cari nama desa: hanya desa itu yang tampil.
        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->set('cari', $this->desaSatuDuta->nama_desa_kelurahan)
            ->assertSee($this->desaSatuDuta->nama_desa_kelurahan)
            ->assertDontSee($this->desaTanpaDuta->nama_desa_kelurahan)
            ->assertDontSee($desaLain->nama_desa_kelurahan);

        // (b) Cari nama kecamatan fixture. Nama desa-desa fixture tidak memuat nama kecamatan
        // (hanya "Desa ..."), jadi hasil hanya bisa muncul lewat pencocokan kolom wilayah —
        // cabang yang sebelumnya tidak pernah dieksekusi test.
        $komponen = Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->set('cari', $this->kecamatan->nama_kecamatan);

        $baris = $komponen->viewData('baris');

        $this->assertNotEmpty($baris, 'Pencarian nama kecamatan tidak menghasilkan baris apa pun.');

        foreach ($baris as $item) {
            $this->assertSame(
                $this->kecamatan->id,
                $item['kecamatan_id'],
                'Pencarian kecamatan memuat desa dari kecamatan lain.'
            );
            $this->assertStringContainsString($this->kecamatan->nama_kecamatan, (string) $item['wilayah']);
            $this->assertStringNotContainsString($this->kecamatan->nama_kecamatan, (string) $item['nama']);
        }

        $komponen->assertSee($this->desaSatuDuta->nama_desa_kelurahan)
            ->assertSee($this->desaTanpaDuta->nama_desa_kelurahan)
            ->assertDontSee($desaLain->nama_desa_kelurahan);

        // (c) Tidak ada hasil.
        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->set('cari', 'kata-yang-tidak-ada')
            ->assertSee('Tidak ada desa yang cocok');
    }

    public function test_status_saring_yang_tidak_dikenal_diabaikan(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->call('pilihStatusDuta', 'asing')
            ->assertSet('statusDuta', 'semua');
    }

    public function test_pindah_tab_mereset_saringan_duta(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->call('pilihStatusDuta', 'tanpa')
            ->call('pilihTab', 'desa')
            ->assertSet('statusDuta', 'semua')
            ->assertSet('tab', 'desa');
    }

    /**
     * T1: aturan hitung adalah `status_pendaftaran = disetujui` DAN `status_aktif = 1`.
     * Tiap desa di bawah melanggar tepat satu kaki predikat, sehingga implementasi yang hanya
     * memfilter salah satu kolom akan menghitungnya sebagai punya duta dan test ini gagal.
     */
    public function test_hanya_duta_disetujui_dan_aktif_yang_dihitung(): void
    {
        $this->actingAs($this->superAdmin);

        $desaMenungguAktif = $this->buatDesa('Desa Menunggu Aktif Uji');
        $desaDisetujuiNonaktif = $this->buatDesa('Desa Disetujui Nonaktif Uji');
        $desaDitolakAktif = $this->buatDesa('Desa Ditolak Aktif Uji');

        $this->buatDuta($desaMenungguAktif, 'Duta Menunggu Tetapi Aktif', DutaOlahraga::STATUS_MENUNGGU, true);
        $this->buatDuta($desaDisetujuiNonaktif, 'Duta Disetujui Tetapi Nonaktif', DutaOlahraga::STATUS_DISETUJUI, false);
        $this->buatDuta($desaDitolakAktif, 'Duta Ditolak Tetapi Aktif', DutaOlahraga::STATUS_DITOLAK, true);

        $komponen = Livewire::test(ApmoSurveiWilayah::class)->call('pilihTab', 'duta');
        $baris = collect($komponen->viewData('baris'))->keyBy('id');
        $html = $komponen->html();

        $desaUji = [$desaMenungguAktif, $desaDisetujuiNonaktif, $desaDitolakAktif];

        foreach ($desaUji as $desa) {
            $item = $baris->get($desa->id);

            $this->assertIsArray($item, 'Desa '.$desa->nama_desa_kelurahan.' tidak dirender di tab duta.');
            $this->assertSame(0, (int) $item['jumlah_duta'], 'Desa '.$desa->nama_desa_kelurahan.' dihitung punya duta padahal gagal satu kaki predikat.');
            $this->assertSame([], $item['duta'], 'Daftar nama duta desa '.$desa->nama_desa_kelurahan.' harus kosong.');

            $this->assertStringContainsString(
                'Tanpa duta',
                $this->barisTabel($html, $desa->nama_desa_kelurahan),
                'Badge baris desa '.$desa->nama_desa_kelurahan.' harus "Tanpa duta".'
            );
        }

        // Nama duta yang gagal satu kaki predikat tidak pernah tampil di layar.
        $komponen->assertDontSee('Duta Menunggu Tetapi Aktif')
            ->assertDontSee('Duta Disetujui Tetapi Nonaktif')
            ->assertDontSee('Duta Ditolak Tetapi Aktif');
    }

    /**
     * T3: kartu KPI, chip saringan, dan baris tabel diturunkan dari koleksi desa yang sama,
     * sehingga empat hubungan berikut tidak boleh berselisih.
     */
    public function test_kpi_rekap_duta_konsisten_dengan_baris_dan_kartu(): void
    {
        $this->actingAs($this->superAdmin);

        $this->buatDuta($this->desaSatuDuta, 'Duta KPI Tunggal Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta KPI Ganda A Uji');
        $this->buatDuta($this->desaDutaGanda, 'Duta KPI Ganda B Uji');

        $komponen = Livewire::test(ApmoSurveiWilayah::class)->call('pilihTab', 'duta');
        $ringkasan = $komponen->viewData('ringkasan');
        $baris = $komponen->viewData('baris');
        $html = $komponen->html();

        $jumlahPerDesa = array_map(fn (array $item) => (int) $item['jumlah_duta'], $baris);

        // Relasi antar angka ringkasan.
        $this->assertCount($ringkasan['desaTotal'], $baris, 'Jumlah baris tabel harus sama dengan jumlah desa master.');
        $this->assertSame(array_sum($jumlahPerDesa), $ringkasan['totalDuta'], 'Total Duta harus sama dengan jumlah jumlah_duta seluruh baris.');
        $this->assertSame(
            $ringkasan['desaTotal'],
            $ringkasan['desaPunyaDuta'] + $ringkasan['desaTanpaDuta'],
            'Desa punya duta + desa tanpa duta harus menutup seluruh desa master.'
        );
        $this->assertSame(
            count(array_filter($jumlahPerDesa, fn (int $n) => $n > 1)),
            $ringkasan['desaDutaGanda'],
            'Desa Duta Ganda harus sama dengan jumlah baris berjumlah_duta > 1.'
        );
        $this->assertSame(
            count(array_filter($jumlahPerDesa, fn (int $n) => $n === 0)),
            $ringkasan['desaTanpaDuta'],
            'Desa Tanpa Duta harus sama dengan jumlah baris berjumlah_duta 0.'
        );

        // Chip saringan menghasilkan jumlah baris yang sama dengan KPI.
        $komponen->call('pilihStatusDuta', 'tanpa');
        $this->assertCount($ringkasan['desaTanpaDuta'], $komponen->viewData('baris'));

        $komponen->call('pilihStatusDuta', 'ganda');
        $this->assertCount($ringkasan['desaDutaGanda'], $komponen->viewData('baris'));

        $komponen->call('pilihStatusDuta', 'semua');
        $this->assertCount($ringkasan['desaTotal'], $komponen->viewData('baris'));

        // Teks kartu yang dirender memakai angka ringkasan yang sama.
        $this->assertSame(number_format($ringkasan['totalDuta']), $this->nilaiKartu($html, 'Total Duta'));
        $this->assertSame(number_format($ringkasan['desaPunyaDuta']), $this->nilaiKartu($html, 'Desa Punya Duta'));
        $this->assertSame(number_format($ringkasan['desaTanpaDuta']), $this->nilaiKartu($html, 'Desa Tanpa Duta'));
        $this->assertSame(number_format($ringkasan['desaDutaGanda']), $this->nilaiKartu($html, 'Desa Duta Ganda'));
    }

    /** T5: query string sah dipakai, query string asing jatuh ke default tanpa error. */
    public function test_query_string_sah_di_mount_dipakai(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::withQueryParams([
            'tab' => 'duta',
            'duta' => 'tanpa',
            'urut' => 'total',
            'arah' => 'desc',
        ])
            ->test(ApmoSurveiWilayah::class)
            ->assertSet('tab', 'duta')
            ->assertSet('statusDuta', 'tanpa')
            ->assertSet('urut', 'total')
            ->assertSet('arah', 'desc');

        // Jangan tinggalkan query params menempel di manager untuk test berikutnya.
        Livewire::withQueryParams([]);
    }

    public function test_query_string_asing_di_mount_jatuh_ke_default(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::withQueryParams([
            'tab' => 'asing',
            'duta' => 'asing',
            'urut' => 'asing',
            'arah' => 'asing',
        ])
            ->test(ApmoSurveiWilayah::class)
            ->assertSet('tab', 'kecamatan')
            ->assertSet('statusDuta', 'semua')
            ->assertSet('urut', 'nama')
            ->assertSet('arah', 'asc');

        Livewire::withQueryParams([]);
    }

    /** T6: lebih dari dua duta menampilkan badge jumlah dan sisa nama pada tooltip. */
    public function test_desa_dengan_tiga_duta_menampilkan_badge_ganda_dan_sisa_nama(): void
    {
        $this->actingAs($this->superAdmin);

        $this->buatDuta($this->desaDutaGanda, 'Alpha Tiga Uji');
        $this->buatDuta($this->desaDutaGanda, 'Beta Tiga Uji');
        $this->buatDuta($this->desaDutaGanda, 'Gamma "Kutip" Tiga Uji');

        $komponen = Livewire::test(ApmoSurveiWilayah::class)->call('pilihTab', 'duta');

        $baris = $this->barisTabel($komponen->html(), $this->desaDutaGanda->nama_desa_kelurahan);

        $this->assertStringContainsString('Duta ganda (3)', $baris);
        $this->assertStringContainsString('Alpha Tiga Uji', $baris);
        $this->assertStringContainsString('Beta Tiga Uji', $baris);

        // Dua nama pertama tampil, sisanya diringkas "+1" dan namanya ada di title (ter-escape).
        $this->assertStringContainsString('>+1</span>', $baris);
        $this->assertStringContainsString('title="Duta lainnya: Gamma &quot;Kutip&quot; Tiga Uji"', $baris);
    }

    /** T7a: tab duta sengaja tidak dapat diekspor; endpoint ekspor menolak nilai level duta. */
    public function test_ekspor_ditolak_dan_tombol_ekspor_absen_di_tab_duta(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->assertDontSee('Ekspor Excel')
            ->assertDontSeeHtml('/admin/apmo/wilayah/export');

        // `tab` jatuh ke parameter `level`, dan "duta" bukan level ekspor yang dikenal.
        $this->get(route('admin.apmo.wilayah.export', ['tab' => 'duta']))->assertStatus(422);
        $this->get(route('admin.apmo.wilayah.export', ['level' => 'duta']))->assertStatus(422);
    }

    /** T7b: nama duta berasal dari form pendaftaran; harus ter-escape dan tanpa PII di DOM. */
    public function test_nama_duta_berbahaya_ter_escape_dan_pii_tidak_bocor(): void
    {
        $this->actingAs($this->superAdmin);

        $namaBerbahaya = '<script>alert(1)</script>Duta XSS Uji';

        $this->buatDuta($this->desaSatuDuta, $namaBerbahaya, DutaOlahraga::STATUS_DISETUJUI, true, [
            'nomor_telepon' => '081299998888',
            'email' => 'rahasia.pii.duta@contoh.id',
            'alamat_domisili' => 'Jalan Rahasia PII Nomor Sembilan',
            'nama_bank' => 'Bank Rahasia PII',
            'nomor_rekening' => '998877665544',
            'tanggal_lahir' => '1990-01-02',
        ]);

        $komponen = Livewire::test(ApmoSurveiWilayah::class)->call('pilihTab', 'duta');
        $html = $komponen->html();
        $baris = $this->barisTabel($html, $this->desaSatuDuta->nama_desa_kelurahan);

        // Nama tampil sebagai teks ter-escape, markup mentahnya tidak pernah masuk DOM.
        $this->assertStringContainsString(e($namaBerbahaya), $baris);
        $this->assertStringNotContainsString($namaBerbahaya, $baris);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        // Tidak ada satu pun PII duta yang ikut ke layar.
        foreach ([
            '081299998888',
            'rahasia.pii.duta@contoh.id',
            'Jalan Rahasia PII Nomor Sembilan',
            'Bank Rahasia PII',
            '998877665544',
            '1990-01-02',
        ] as $pii) {
            $this->assertStringNotContainsString($pii, $html, 'Data pribadi duta bocor ke DOM: '.$pii);
        }
    }

    /** C1: copy KPI harus jujur bahwa hanya duta disetujui & aktif yang dihitung. */
    public function test_kpi_menyebut_duta_dihitung_disetujui_dan_aktif(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'duta')
            ->assertSee('Belum ada duta aktif')
            ->assertSee('Duta dihitung: disetujui & aktif')
            ->assertDontSee('Belum ada duta terdaftar');
    }
}
