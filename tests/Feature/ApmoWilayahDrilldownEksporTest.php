<?php

namespace Tests\Feature;

use App\Livewire\Backend\Kormi\Apmo\ApmoSurveiWilayah;
use App\Models\Core\Pengguna;
use App\Models\Core\Peran;
use App\Models\Kormi\AngketApmo;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use App\Support\PenulisXlsx;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Bukti drill-down Kecamatan -> Desa -> daftar isian dan ekspor .xlsx pada halaman
 * /admin/apmo/wilayah.
 *
 * Semua isian dibuat di dalam transaksi (DatabaseTransactions) lalu di-rollback, sehingga data
 * demo di DB dev tidak berubah. Nama wilayah diberi token acak supaya baris uji tidak bertabrakan
 * dengan isian demo yang kebetulan memakai nama kecamatan/desa yang sama.
 */
class ApmoWilayahDrilldownEksporTest extends TestCase
{
    use DatabaseTransactions;

    protected Pengguna $superAdmin;

    protected Pengguna $pegiat;

    protected Kecamatan $kecamatanA;

    protected Kecamatan $kecamatanB;

    /** Dua desa bernama sama di kecamatan berbeda — meniru 22 nama kembar di data master. */
    protected string $namaDesaKembar;

    protected DesaKelurahan $desaKembarA;

    protected DesaKelurahan $desaKembarB;

    protected DesaKelurahan $desaKosongA;

    protected function setUp(): void
    {
        parent::setUp();

        $peranSuper = Peran::firstOrCreate(
            ['slug' => 'super-admin'],
            ['nama_peran' => 'Super Administrator', 'deskripsi' => 'Akses penuh sistem']
        );

        $peranPegiat = Peran::firstOrCreate(
            ['slug' => 'pegiat-olahraga'],
            ['nama_peran' => 'Masyarakat / Pegiat Olahraga', 'deskripsi' => 'Warga']
        );

        $this->superAdmin = $this->buatPengguna('Super Uji Drilldown', $peranSuper->id);
        $this->pegiat = $this->buatPengguna('Pegiat Uji Drilldown', $peranPegiat->id);

        $token = Str::upper(Str::random(5));

        $this->kecamatanA = Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Uji Ekspor A '.$token,
            'slug' => 'kecamatan-uji-ekspor-a-'.Str::lower($token),
        ]);

        $this->kecamatanB = Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Uji Ekspor B '.$token,
            'slug' => 'kecamatan-uji-ekspor-b-'.Str::lower($token),
        ]);

        $this->namaDesaKembar = 'Desa Kembar Uji '.$token;

        $this->desaKembarA = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatanA->id,
            'nama_desa_kelurahan' => $this->namaDesaKembar,
            'slug' => 'desa-kembar-uji-a-'.Str::lower($token),
            'jenis' => 'desa',
        ]);

        $this->desaKembarB = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatanB->id,
            'nama_desa_kelurahan' => $this->namaDesaKembar,
            'slug' => 'desa-kembar-uji-b-'.Str::lower($token),
            'jenis' => 'desa',
        ]);

        $this->desaKosongA = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatanA->id,
            'nama_desa_kelurahan' => 'Kelurahan Uji Sepi '.$token,
            'slug' => 'kelurahan-uji-sepi-'.Str::lower($token),
            'jenis' => 'kelurahan',
        ]);

        // 3 isian di desa kembar milik kecamatan A, 2 isian di desa kembar milik kecamatan B,
        // dan nol isian di kelurahan kosong milik kecamatan A.
        $this->buatIsian('Responden A Satu', $this->kecamatanA, $this->desaKembarA, '-3 days', 30, 170, 65);
        $this->buatIsian('Responden A Dua', $this->kecamatanA, $this->desaKembarA, '-2 days', 41, 160, 78);
        $this->buatIsian('Responden A Tiga', $this->kecamatanA, $this->desaKembarA, '-1 days', 25, 175, 70);
        $this->buatIsian('Responden B Satu', $this->kecamatanB, $this->desaKembarB, '-4 days', 35, 165, 60);
        $this->buatIsian('Responden B Dua', $this->kecamatanB, $this->desaKembarB, '-5 days', 29, 150, 55);
    }

    // ------------------------------------------------------------------ fixture

    private function buatPengguna(string $nama, string $peranId): Pengguna
    {
        return Pengguna::create([
            'peran_id' => $peranId,
            'nama_lengkap' => $nama,
            'email' => 'uji.drilldown.'.uniqid().'@contoh.id',
            'kata_sandi' => 'rahasia-uji-123',
            'status_aktif' => true,
        ]);
    }

    /**
     * Isian ditulis UPPERCASE dengan spasi tepi pada wilayahnya: hanya normalisasi
     * LOWER(TRIM(..)) yang sama yang bisa tetap mempertemukannya dengan data master.
     */
    private function buatIsian(
        string $nama,
        Kecamatan $kecamatan,
        DesaKelurahan $desa,
        string $umurRelatif,
        int $usia,
        int $tinggi,
        int $berat,
    ): AngketApmo {
        return AngketApmo::create([
            'pengguna_id' => $this->pegiat->id,
            'nama_lengkap' => $nama,
            'usia' => $usia,
            'jenis_kelamin' => 'pria',
            'tinggi_badan' => $tinggi,
            'berat_badan' => $berat,
            'alamat' => 'Alamat uji drilldown',
            'kecamatan' => '  '.Str::upper($kecamatan->nama_kecamatan).' ',
            'desa' => ' '.$desa->nama_desa_kelurahan,
            'kabupaten_kota' => 'Kabupaten Bandung',
            'pekerjaan' => 'lainnya',
            'pekerjaan_lainnya' => 'Wirausaha '.$nama,
            'melakukan_olahraga' => true,
            'dibuat_pada' => Carbon::parse($umurRelatif, 'Asia/Jakarta')->setTime(9, 30, 0),
        ]);
    }

    /** Baris rekap desa kembar milik kecamatan A. @return array<string,mixed>|null */
    private function barisDesaUji(array $desa): ?array
    {
        return collect($desa)->firstWhere('id', $this->desaKembarA->id);
    }

    /** Hitung query yang dijalankan sebuah closure pada service rekap yang baru. */
    private function jumlahQuery(callable $jalan): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $jalan();
        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    }

    // ---------------------------------------------------- helper berkas .xlsx

    /** Buka tautan ekspor sebagai super admin dan kembalikan arsip .xlsx yang sudah terurai. */
    private function unduh(array $param): array
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', $param));
        $respons->assertOk();
        $respons->assertHeader('Content-Type', PenulisXlsx::TIPE_MIME);

        return $this->uraiArsip($respons->streamedContent());
    }

    /** @return array{isi: array<string,string>, lembar: string, baris: int, nama: string} */
    private function uraiArsip(string $berkas): array
    {
        $this->assertSame('PK', substr($berkas, 0, 2), 'Berkas ekspor harus arsip ZIP, bukan CSV atau HTML.');
        $this->assertSame("PK\x03\x04", substr($berkas, 0, 4), 'Magic bytes arsip .xlsx tidak sesuai.');
        $this->assertGreaterThan(400, strlen($berkas), 'Berkas ekspor terlalu kecil untuk workbook sungguhan.');

        $jalur = tempnam(sys_get_temp_dir(), 'kormi-xlsx-uji-');
        file_put_contents($jalur, $berkas);

        $zip = new \ZipArchive;

        if ($zip->open($jalur) !== true) {
            $zip->close();
            unlink($jalur);
            $this->fail('Arsip .xlsx hasil ekspor tidak dapat dibuka sebagai ZIP.');
        }

        $isi = [];

        for ($nomor = 0; $nomor < $zip->numFiles; $nomor++) {
            $namaBagian = (string) $zip->getNameIndex($nomor);
            $isi[$namaBagian] = (string) $zip->getFromName($namaBagian);
        }

        $zip->close();
        unlink($jalur);

        foreach ([
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/workbook.xml',
            'xl/_rels/workbook.xml.rels',
            'xl/styles.xml',
            'xl/worksheets/sheet1.xml',
        ] as $bagian) {
            $this->assertArrayHasKey($bagian, $isi, 'Berkas .xlsx kehilangan bagian wajib '.$bagian.'.');
        }

        return [
            'isi' => $isi,
            'lembar' => $isi['xl/worksheets/sheet1.xml'],
            'baris' => substr_count($isi['xl/worksheets/sheet1.xml'], '<row '),
            'nama' => $isi['xl/workbook.xml'],
        ];
    }

    /** Nama berkas dari header Content-Disposition. */
    private function namaBerkas(array $param): string
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', $param));
        $respons->assertOk();

        preg_match('/filename="([^"]+)"/', (string) $respons->headers->get('Content-Disposition'), $cocok);

        $this->assertNotEmpty($cocok[1] ?? '', 'Header Content-Disposition harus menyebut nama berkas .xlsx.');

        return $cocok[1];
    }

    // ------------------------------------------------ INVARIAN A: angka == baris daftar

    public function test_jumlah_isian_di_rekap_sama_dengan_jumlah_baris_daftar_isian(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $baris = $this->barisDesaUji($rekap->rekap()['desa']);

        $this->assertNotNull($baris, 'Desa uji harus muncul di rekap desa.');
        $this->assertSame(3, $baris['total'], 'Sel "Jumlah Isian" desa kembar A harus 3.');

        $daftar = $rekap->daftarIsian($rekap->wilayahDariDesa($baris));

        $this->assertSame($baris['total'], $daftar['total']);
        $this->assertCount($baris['total'], $daftar['baris'], 'Daftar isian harus sebanding dengan angka rekapnya.');
        $this->assertSame('Responden A Tiga', $daftar['baris'][0]['nama_lengkap'], 'Isian terbaru harus lebih dulu.');
        $this->assertStringNotContainsString(
            'Responden B',
            implode('|', array_column($daftar['baris'], 'nama_lengkap')),
            'Isian kecamatan lain tidak boleh masuk daftar desa ini.'
        );
    }

    public function test_kunci_wilayah_menyatukan_huruf_dan_spasi_sama_untuk_rekap_dan_daftar(): void
    {
        $this->assertSame('kecamatan uji', RekapSurveiApmoWilayah::kunci('  KECAMATAN UJI  '));
        $this->assertSame('', RekapSurveiApmoWilayah::kunci(null));

        $baris = $this->barisDesaUji(app(RekapSurveiApmoWilayah::class)->rekap()['desa']);

        // Baris master memakai nama asli, isian disimpan uppercase — keduanya harus bertemu.
        $this->assertSame($this->kecamatanA->nama_kecamatan, $baris['wilayah']);
        $this->assertSame($this->namaDesaKembar, $baris['nama']);
        $this->assertSame(3, $baris['total']);
    }

    // ------------------------------------- INVARIAN B: desa terisi + desa kosong tampil

    public function test_daftar_desa_sejalan_dengan_desa_terisi_dan_tetap_menampilkan_yang_kosong(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $data = $rekap->rekap();

        $kecamatan = collect($data['kecamatan'])->firstWhere('id', $this->kecamatanA->id);
        $desa = $rekap->desaPerKecamatan($data['desa'], $this->kecamatanA->id, 'nama', 'asc');

        $this->assertCount(2, $desa, 'Blok kecamatan hanya memuat desanya sendiri.');
        $this->assertSame($kecamatan['jumlah_desa'], count($desa), 'Banyak baris anak = kolom Total Desa.');
        $this->assertSame(
            $kecamatan['desa_terisi'],
            collect($desa)->where('total', '>', 0)->count(),
            'Desa Terisi harus sama dengan banyaknya baris anak yang bersisian.'
        );
        $this->assertSame(1, $kecamatan['desa_terisi']);
        $this->assertSame(3, $kecamatan['total']);

        $kosong = collect($desa)->firstWhere('id', $this->desaKosongA->id);
        $this->assertNotNull($kosong, 'Desa tanpa isian tetap harus muncul di daftar.');
        $this->assertSame(0, $kosong['total']);
        $this->assertSame('Belum input', KolomLaporanApmo::desa($kosong)['status']);
        $this->assertSame('Kelurahan', KolomLaporanApmo::desa($kosong)['jenis']);

        // Nama kembar: desa kecamatan B tidak boleh ikut masuk ke blok kecamatan A.
        $this->assertNull(collect($desa)->firstWhere('id', $this->desaKembarB->id));
        $this->assertContains($this->namaDesaKembar, array_column($desa, 'nama'));
    }

    public function test_blok_rincian_kecamatan_munculkan_desa_belum_input_di_layar(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->assertSet('kecamatanTerpilih', $this->kecamatanA->id)
            ->assertSee('Desa/kelurahan di Kecamatan '.$this->kecamatanA->nama_kecamatan)
            ->assertSee($this->namaDesaKembar)
            ->assertSee('Kelurahan Uji Sepi')
            ->assertSee('sudah mengirim isian')
            ->assertSee('Ekspor daftar desa');
    }

    // ------------------------------------------------------- drill-down + daftar isian

    public function test_membuka_desa_munculkan_daftar_isian_bersama_angka_jujurnya(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->call('bukaDesa', $this->desaKembarA->id)
            ->assertSet('desaTerpilih', $this->desaKembarA->id)
            ->assertSee('Daftar isian survei')
            ->assertSee('Responden A Satu')
            ->assertSee('Responden A Tiga')
            ->assertSee('Menampilkan 3 dari 3 isian')
            ->assertSee('Kabupaten Bandung')
            ->assertSee('L/P')
            ->assertDontSee('Responden B Satu')
            ->assertDontSee('isian berikutnya belum dimuat');
    }

    public function test_tab_desa_membuka_daftar_isian_langsung_tanpa_blok_kecamatan(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'desa')
            ->assertSet('kecamatanTerpilih', null)
            ->assertSet('desaTerpilih', null)
            ->call('bukaDesa', $this->desaKembarA->id)
            ->assertSee('Daftar isian survei')
            ->assertSee('Responden A Dua')
            ->assertDontSee('Desa/kelurahan di Kecamatan');
    }

    public function test_id_wilayah_asing_di_url_tidak_menjatuhkan_halaman(): void
    {
        $this->actingAs($this->superAdmin);

        $asing = (string) Str::uuid();

        // Deep-link dari tautan lama atau master yang sudah dihapus: blok anak dianggap kosong.
        Livewire::test(ApmoSurveiWilayah::class)
            ->set('kecamatanTerpilih', $asing)
            ->assertSee('Total Isian Survei')
            ->assertDontSee('Desa/kelurahan di Kecamatan');

        Livewire::test(ApmoSurveiWilayah::class)
            ->set('kecamatanTerpilih', $this->kecamatanA->id)
            ->set('desaTerpilih', $asing)
            ->assertSee('Desa/kelurahan di Kecamatan')
            ->assertSee($this->namaDesaKembar)
            ->assertDontSee('Daftar isian survei');
    }

    public function test_pasangan_wilayah_hanya_sah_bila_desa_anak_kecamatannya(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);

        $this->assertNull($rekap->pasanganWilayah($this->kecamatanA->id, $this->desaKembarB->id));
        $this->assertNull($rekap->pasanganWilayah($this->kecamatanB->id, $this->desaKembarA->id));
        $this->assertNull($rekap->pasanganWilayah(null, $this->desaKembarA->id));
        $this->assertNull($rekap->kecamatanDipilih((string) Str::uuid()));

        $pasangan = $rekap->pasanganWilayah($this->kecamatanA->id, $this->desaKembarA->id);

        $this->assertNotNull($pasangan);
        $this->assertSame($this->kecamatanA->nama_kecamatan, $pasangan['kecamatan']);
        $this->assertSame($this->namaDesaKembar, $pasangan['desa']);
        $this->assertSame($this->kecamatanA->id, $pasangan['kecamatan_id']);

        // Nama kembar: angka tiap sisi berdiri sendiri, bukan gabungan keduanya.
        $this->assertSame(3, $rekap->daftarIsian($pasangan)['total']);
        $this->assertSame(
            2,
            $rekap->daftarIsian($rekap->pasanganWilayah($this->kecamatanB->id, $this->desaKembarB->id))['total']
        );
    }

    public function test_muat_isian_berikut_menambah_batas_tanpa_mengubah_wilayah(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaDesa', $this->desaKembarA->id)
            ->call('muatIsianBerikut')
            ->assertSet('batasIsian', RekapSurveiApmoWilayah::BATAS_ISIAN * 2)
            ->assertSet('desaTerpilih', $this->desaKembarA->id);
    }

    // --------------------------------------------------------- INVARIAN D: tanpa param

    public function test_halaman_tetap_menampilkan_rekap_kecamatan_tanpa_param(): void
    {
        $this->actingAs($this->superAdmin);

        $this->get(route('admin.apmo.wilayah'))
            ->assertOk()
            ->assertSee('Monitoring Survei APMO per Wilayah')
            ->assertSee('Total Isian Survei')
            ->assertSee('Kec. '.$this->kecamatanA->nama_kecamatan)
            ->assertSee('Desa Terisi')
            ->assertDontSee('Daftar isian survei');
    }

    public function test_drilldown_dan_daftar_isian_terbuka_langsung_dari_url(): void
    {
        $this->actingAs($this->superAdmin);

        $this->get(route('admin.apmo.wilayah', ['tab' => 'kecamatan', 'kecamatan' => $this->kecamatanA->id]))
            ->assertOk()
            ->assertSee('Desa/kelurahan di Kecamatan '.$this->kecamatanA->nama_kecamatan)
            ->assertSee('Kelurahan Uji Sepi')
            ->assertDontSee('Daftar isian survei');

        $this->get(route('admin.apmo.wilayah', [
            'tab' => 'kecamatan',
            'kecamatan' => $this->kecamatanA->id,
            'desa' => $this->desaKembarA->id,
        ]))
            ->assertOk()
            ->assertSee('Daftar isian survei')
            ->assertSee('Menampilkan 3 dari 3 isian');
    }

    // -------------------------------------------------------------------- ekspor xlsx

    public function test_ekspor_isian_jumlah_barisnya_sama_dengan_daftar_yang_dibaca(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $wilayah = $rekap->pasanganWilayah($this->kecamatanA->id, $this->desaKembarA->id);

        $arsip = $this->unduh([
            'level' => 'isian',
            'kecamatan' => $this->kecamatanA->id,
            'desa' => $this->desaKembarA->id,
        ]);

        // 1 baris kepala + 3 isian, sama dengan angka "Jumlah Isian" desa tersebut.
        $this->assertSame(1 + 3, $arsip['baris'], 'Baris Excel harus = 1 kepala + Jumlah Isian desa itu.');

        foreach (KolomLaporanApmo::kolomIsian() as $kolom) {
            $this->assertStringContainsString($kolom['label'], $arsip['lembar'], 'Kepala kolom '.$kolom['label'].' hilang.');
        }

        $this->assertStringContainsString('Responden A Satu', $arsip['lembar']);
        $this->assertStringContainsString('Kabupaten Bandung', $arsip['lembar']);
        $this->assertStringNotContainsString('Responden B Satu', $arsip['lembar'], 'Desa bernama kembar tidak boleh tercampur.');
        $this->assertStringNotContainsString('Kelurahan Uji Sepi', $arsip['lembar'], 'Desa lain milik kecamatan sama tidak boleh ikut.');

        // Baris 2 = isian terbaru (Responden A Tiga, 25 th, 175/70), baris 4 = Responden A Satu.
        $this->assertStringContainsString('<c r="A2" s="2"><v>', $arsip['lembar'], 'Tanggal harus sel bertanggal, bukan teks.');
        $this->assertStringContainsString('<c r="D2"><v>25</v>', $arsip['lembar'], 'Usia ditulis sebagai angka.');
        $this->assertStringContainsString('<c r="K4"><v>22.5</v>', $arsip['lembar'], 'IMT 65 kg / 1,70 m = 22,5 sebagai angka.');
        $this->assertStringContainsString('Wirausaha Responden A Satu', $arsip['lembar'], 'Pekerjaan "lainnya" menampakkan teks aslinya.');
        $this->assertStringContainsString('<is><t xml:space="preserve">L</t>', $arsip['lembar'], 'Kolom L/P memakai inisial.');
    }

    public function test_ekspor_rekap_kecamatan_memakai_kolom_dan_baris_yang_tampil(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $jumlah = count($rekap->saringDanUrut($rekap->rekap()['kecamatan'], '', 'nama', 'asc'));

        $arsip = $this->unduh(['level' => 'kecamatan', 'urut' => 'nama', 'arah' => 'asc']);

        $this->assertSame(1 + $jumlah, $arsip['baris'], 'Baris Excel = 1 kepala + seluruh kecamatan.');
        $this->assertStringContainsString('Cakupan Desa (%)', $arsip['lembar']);
        $this->assertStringContainsString('Jumlah Isian', $arsip['lembar']);
        $this->assertStringContainsString('Sudah input', $arsip['lembar']);
        $this->assertStringContainsString('Belum input', $arsip['lembar']);
        $this->assertStringContainsString($this->kecamatanA->nama_kecamatan, $arsip['lembar']);
        $this->assertStringContainsString('name="Rekap Kecamatan"', $arsip['nama']);
    }

    public function test_ekspor_desa_per_kecamatan_hanya_memuat_desa_kecamatan_itu(): void
    {
        $arsip = $this->unduh(['level' => 'desa', 'kecamatan' => $this->kecamatanA->id]);

        $this->assertSame(1 + 2, $arsip['baris'], 'Hanya 2 desa milik kecamatan A.');
        $this->assertStringContainsString($this->namaDesaKembar, $arsip['lembar']);
        $this->assertStringContainsString('Kelurahan Uji Sepi', $arsip['lembar']);
        $this->assertStringContainsString('Desa '.$this->kecamatanA->nama_kecamatan, $arsip['nama']);
        $this->assertStringContainsString('cari', $this->namaBerkas(['level' => 'desa', 'cari' => 'Uji Ekspor']) === ''
            ? '' : 'cari');

        // Tanpa kecamatan, level desa memuat SELURUH desa sehingga barisnya lebih banyak.
        $semua = $this->unduh(['level' => 'desa']);
        $this->assertGreaterThan($arsip['baris'], $semua['baris']);
    }

    public function test_nama_berkas_ekspor_berbahasa_indonesia_dan_deskriptif(): void
    {
        $isian = $this->namaBerkas([
            'level' => 'isian',
            'kecamatan' => $this->kecamatanA->id,
            'desa' => $this->desaKembarA->id,
        ]);
        $this->assertMatchesRegularExpression(
            '/^isian-survei-apmo-kecamatan-uji-ekspor-a-[a-z0-9]+-desa-kembar-uji-[a-z0-9]+-\d{4}-\d{2}-\d{2}\.xlsx$/',
            $isian,
        );

        $rekap = $this->namaBerkas(['level' => 'kecamatan']);
        $this->assertMatchesRegularExpression('/^rekap-wilayah-apmo-kecamatan-\d{4}-\d{2}-\d{2}\.xlsx$/', $rekap);

        $desa = $this->namaBerkas(['level' => 'desa', 'kecamatan' => $this->kecamatanA->id]);
        $this->assertMatchesRegularExpression('/^rekap-wilayah-apmo-desa-kecamatan-uji-ekspor-a-\S+-\d{4}-\d{2}-\d{2}\.xlsx$/', $desa);
    }

    public function test_ekspor_hasil_kosong_tetap_menghasilkan_berkas_valid(): void
    {
        $arsip = $this->unduh([
            'level' => 'kecamatan',
            'cari' => 'wilayah-yang-pasti-tidak-ada-'.Str::random(8),
        ]);

        $this->assertSame(1, $arsip['baris'], 'Tanpa hasil, berkas tetap punya satu baris kepala.');
        $this->assertStringContainsString('Kecamatan', $arsip['lembar']);
        $this->assertStringContainsString('A1:G1', $arsip['lembar'], 'Dimension berkas kosong tetap menyebut lebar kolom.');
    }

    public function test_param_ekspor_yang_tidak_dikenal_ditolak_dengan_pesan_indonesia(): void
    {
        $this->actingAs($this->superAdmin);
        $this->withoutExceptionHandling();

        try {
            $this->get(route('admin.apmo.wilayah.export', ['level' => 'pdf']));
            $this->fail('Level ekspor tak dikenal seharusnya ditolak.');
        } catch (HttpException $salah) {
            $this->assertSame(422, $salah->getStatusCode());
            $this->assertSame('Level ekspor Excel tersebut tidak dikenal.', $salah->getMessage());
        }

        try {
            $this->get(route('admin.apmo.wilayah.export', ['level' => 'isian']));
            $this->fail('Ekspor isian tanpa wilayah seharusnya ditolak.');
        } catch (HttpException $salah) {
            $this->assertSame(422, $salah->getStatusCode());
            $this->assertStringContainsString('wajib dipilih', $salah->getMessage());
        }

        try {
            $this->get(route('admin.apmo.wilayah.export', ['urut' => 'nama_desa']));
            $this->fail('Dasar pengurutan tak dikenal seharusnya ditolak.');
        } catch (HttpException $salah) {
            $this->assertSame(422, $salah->getStatusCode());
            $this->assertStringContainsString('pengurutan', $salah->getMessage());
        }

        $this->withExceptionHandling();
    }

    public function test_wilayah_yang_sudah_hilang_menghasilkan_404_bukan_berkas_setengah_jadi(): void
    {
        $this->actingAs($this->superAdmin);
        $this->withoutExceptionHandling();

        try {
            $this->get(route('admin.apmo.wilayah.export', [
                'level' => 'isian',
                'kecamatan' => $this->kecamatanA->id,
                'desa' => $this->desaKembarB->id,
            ]));
            $this->fail('Pasangan wilayah yang tidak cocok seharusnya ditolak.');
        } catch (HttpException $salah) {
            $this->assertSame(404, $salah->getStatusCode());
            $this->assertStringContainsString('tidak termasuk kecamatan', $salah->getMessage());
        }

        try {
            $this->get(route('admin.apmo.wilayah.export', ['level' => 'desa', 'kecamatan' => (string) Str::uuid()]));
            $this->fail('Kecamatan asing seharusnya menghasilkan 404.');
        } catch (HttpException $salah) {
            $this->assertSame(404, $salah->getStatusCode());
            $this->assertStringContainsString('data master wilayah', $salah->getMessage());
        }

        $this->withExceptionHandling();
    }

    public function test_ekspor_hanya_untuk_super_admin(): void
    {
        // Peran lain tidak boleh mengunduh berkas, termasuk lewat panggilan langsung.
        $this->actingAs($this->pegiat)
            ->get(route('admin.apmo.wilayah.export', ['level' => 'kecamatan']))
            ->assertForbidden();

        $this->get(route('admin.apmo.wilayah.export', ['level' => 'isian']))
            ->assertRedirect('/login');
    }

    public function test_setiap_level_menampilkan_tautan_ekspornya_sendiri(): void
    {
        $this->actingAs($this->superAdmin);

        $dasar = route('admin.apmo.wilayah.export');

        Livewire::test(ApmoSurveiWilayah::class)
            ->assertSee($dasar, false)
            ->assertSee('level=kecamatan', false)
            ->assertSee('Ekspor Excel');

        // Level 2 dan 3 baru muncul sesudah barisnya dibuka.
        $belum = Livewire::test(ApmoSurveiWilayah::class)->html();
        $this->assertStringNotContainsString('level=desa', $belum);
        $this->assertStringNotContainsString('level=isian', $belum);

        $desa = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->html();
        $this->assertStringContainsString('level=desa', $desa);
        $this->assertStringContainsString('kecamatan='.$this->kecamatanA->id, $desa);
        $this->assertStringNotContainsString('level=isian', $desa);

        $isian = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->call('bukaDesa', $this->desaKembarA->id)
            ->html();
        $this->assertStringContainsString('level=isian', $isian);
        $this->assertStringContainsString('desa='.$this->desaKembarA->id, $isian);
    }

    public function test_tautan_ekspor_membawa_urutan_dan_kata_yang_sedang_aktif(): void
    {
        $this->actingAs($this->superAdmin);

        $html = Livewire::test(ApmoSurveiWilayah::class)
            ->set('cari', 'Kelurahan Uji Sepi')
            ->call('urutkan', 'total')
            ->html();

        $this->assertStringContainsString('urut=total', $html);
        $this->assertStringContainsString('arah=desc', $html);
        $this->assertStringContainsString('cari=Kelurahan+Uji+Sepi', $html);
    }

    public function test_kata_pencarian_ekspor_sama_dengan_hasil_saring_di_layar(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $data = $rekap->rekap();
        $cari = 'Kecamatan Uji Ekspor';

        $tampil = count($rekap->saringDanUrut($data['kecamatan'], $cari, 'nama', 'asc'));
        $arsip = $this->unduh(['level' => 'kecamatan', 'cari' => $cari]);

        $this->assertSame(1 + $tampil, $arsip['baris'], 'Berkas harus memuat persis hasil pencarian di layar.');
        $this->assertStringContainsString($this->kecamatanA->nama_kecamatan, $arsip['lembar']);
        $this->assertStringContainsString($this->kecamatanB->nama_kecamatan, $arsip['lembar']);
    }

    // ------------------------------------------------------------- service / penulis

    public function test_rekap_dimemo_sehingga_panggilan_berulang_tidak_mengulang_query(): void
    {
        $sekali = $this->jumlahQuery(fn () => app(RekapSurveiApmoWilayah::class)->rekap());
        $tigaKali = $this->jumlahQuery(function () {
            $rekap = app(RekapSurveiApmoWilayah::class);
            $rekap->rekap();
            $rekap->rekap();

            return $rekap->rekap();
        });

        $this->assertGreaterThan(0, $sekali, 'Uji ini tidak berlaku bila rekap tidak membaca database.');
        $this->assertSame($sekali, $tigaKali, 'Memo per-request harus mencegah agregat dijalankan ulang.');
    }

    public function test_baris_rekap_desa_membawa_kecamatan_id_dan_jenis(): void
    {
        $baris = $this->barisDesaUji(app(RekapSurveiApmoWilayah::class)->rekap()['desa']);

        $this->assertSame($this->kecamatanA->id, $baris['kecamatan_id'], 'Level 2 wajib menyaring lewat id, bukan nama.');
        $this->assertSame('desa', $baris['jenis']);
        $this->assertArrayHasKey('terakhir', $baris);
    }

    public function test_penulis_xlsx_mengamankan_karakter_xml_dan_teks_non_ascii(): void
    {
        $penulis = new PenulisXlsx();
        $lembar = $penulis->lembar('Uji "Karakter" [1]', [['kunci' => 'teks', 'label' => 'A & B < "a"', 'tipe' => 'teks']]);
        $lembar->baris(['Andi "Kemarau" <3> & Co “éè”']);

        $arsip = $this->uraiArsip($penulis->bytes());

        $this->assertStringContainsString('A &amp; B &lt; &quot;a&quot;', $arsip['lembar']);
        $this->assertStringContainsString('Andi &quot;Kemarau&quot; &lt;3&gt; &amp; Co', $arsip['lembar']);
        $this->assertStringContainsString('éè', $arsip['lembar'], 'Non-ASCII harus utuh sebagai UTF-8.');
        $this->assertStringContainsString('name="Uji  Karakter  1', $arsip['nama'], 'Karakter terlarang nama sheet dibuang.');
        $penulis->bersihkan();
    }
}
