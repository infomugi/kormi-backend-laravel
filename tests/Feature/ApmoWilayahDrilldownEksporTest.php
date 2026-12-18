<?php

namespace Tests\Feature;

use App\Exports\EksporIsianWilayah;
use App\Exports\EksporRekapWilayah;
use App\Http\Controllers\Backend\Apmo\ExportWilayahApmoController;
use App\Livewire\Backend\Kormi\Apmo\ApmoSurveiWilayah;
use App\Models\Core\Pengguna;
use App\Models\Core\Peran;
use App\Models\Kormi\AngketApmo;
use App\Models\Kormi\DutaOlahraga;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as TipeExcel;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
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

    /** Nama duta yang seharusnya tampil, sudah terurut abjad. */
    protected array $namaDutaA = [];

    protected array $namaDutaB = [];

    /**
     * Nilai PII fixture. Telepon, email, dan alamat tidak boleh muncul di layar maupun berkas
     * manapun; bank + nomor rekening hanya boleh muncul di tab dan berkas Rekap Duta.
     */
    protected array $piiDuta = [];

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

        // Duta Olahraga: 3 di desa kembar A (dibuat sengaja tidak berurutan supaya urutan
        // abjad dibuktikan), 2 di desa kembar B, plus pendaftaran yang tidak boleh tampil.
        // Telepon/email/rekening/alamat diisi untuk membuktikan keempatnya tidak ikut ke layar
        // maupun berkas rekap desa; di tab Rekap Duta hanya bank + rekening yang memang ditampilkan.
        $this->namaDutaA = [
            'Ahmad Uji Duta '.$token,
            'Citra Uji Duta '.$token,
            'Zulaikha Uji Duta '.$token,
        ];

        $this->piiDuta = [
            'nomor_telepon' => '081200000001',
            'email' => 'ahmad.duta.'.Str::lower($token).'@contoh.id',
            'nama_bank' => 'Bank Uji',
            'nomor_rekening' => '9000000000001',
            'alamat_domisili' => 'Alamat Rahasia '.$token,
        ];

        $this->buatDuta($this->kecamatanA, $this->desaKembarA, $this->namaDutaA[2]);
        $this->buatDuta($this->kecamatanA, $this->desaKembarA, $this->namaDutaA[0], $this->piiDuta);
        $this->buatDuta($this->kecamatanA, $this->desaKembarA, $this->namaDutaA[1]);

        $this->namaDutaB = [
            'Budi Uji Duta '.$token,
            'Wawan Uji Duta '.$token,
        ];

        $this->buatDuta($this->kecamatanB, $this->desaKembarB, $this->namaDutaB[1]);
        $this->buatDuta($this->kecamatanB, $this->desaKembarB, $this->namaDutaB[0]);

        // Tiga pendaftaran yang gagal syarat tampil: belum disetujui, ditolak, dan nonaktif.
        $this->buatDuta($this->kecamatanB, $this->desaKembarB, 'Menunggu Uji '.$token, [
            'status_pendaftaran' => DutaOlahraga::STATUS_MENUNGGU,
        ]);
        $this->buatDuta($this->kecamatanB, $this->desaKembarB, 'Ditolak Uji '.$token, [
            'status_pendaftaran' => DutaOlahraga::STATUS_DITOLAK,
        ]);
        $this->buatDuta($this->kecamatanB, $this->desaKembarB, 'Nonaktif Uji '.$token, [
            'status_aktif' => false,
        ]);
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

    /** Isian tambahan dengan teks bebas; dipakai uji formula injection. */
    private function buatIsianKhusus(string $nama, string $kabupaten, string $pekerjaanLainnya, int $menitKeDepan): AngketApmo
    {
        return AngketApmo::create([
            'pengguna_id' => $this->pegiat->id,
            'nama_lengkap' => $nama,
            'usia' => 30,
            'jenis_kelamin' => 'pria',
            'tinggi_badan' => 170,
            'berat_badan' => 65,
            'alamat' => 'Alamat uji rumus',
            'kecamatan' => '  '.Str::upper($this->kecamatanA->nama_kecamatan).' ',
            'desa' => ' '.$this->desaKembarA->nama_desa_kelurahan,
            'kabupaten_kota' => $kabupaten,
            'pekerjaan' => 'lainnya',
            'pekerjaan_lainnya' => $pekerjaanLainnya,
            'melakukan_olahraga' => true,
            'dibuat_pada' => Carbon::now('Asia/Jakarta')->addMinutes($menitKeDepan),
        ]);
    }

    /** Duta default: disetujui + aktif; $tambahan menimpa kolom tertentu (status, PII). */
    private function buatDuta(Kecamatan $kecamatan, DesaKelurahan $desa, string $nama, array $tambahan = []): DutaOlahraga
    {
        return DutaOlahraga::create(array_merge([
            'kecamatan_id' => $kecamatan->id,
            'desa_kelurahan_id' => $desa->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'status_aktif' => true,
            'status_pendaftaran' => DutaOlahraga::STATUS_DISETUJUI,
        ], $tambahan));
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

    /** Buka tautan ekspor sebagai super admin dan baca kembali workbook yang dihasilkan. */
    private function unduh(array $param): array
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', $param));
        $respons->assertOk();
        $respons->assertHeader('Content-Type', ExportWilayahApmoController::TIPE_MIME);
        $respons->assertHeader('Cache-Control', 'no-store, private');
        $this->assertInstanceOf(
            BinaryFileResponse::class,
            $respons->baseResponse,
            'Ekspor harus berupa unduhan berkas .xlsx, bukan HTML/JSON.'
        );

        return $this->bacaWorkbook($respons->baseResponse);
    }

    /**
     * Muat berkas hasil unduhan memakai pembaca PhpSpreadsheet (jalur baca yang sama dengan
     * Excel), lalu hapus berkas sementaranya.
     *
     * @return array{lembar: Worksheet, nama: string, kepala: list<string|null>, baris: int, kolom: string}
     */
    private function bacaWorkbook(BinaryFileResponse $respons): array
    {
        $jalur = $respons->getFile()->getPathname();
        $this->assertFileExists($jalur, 'Berkas .xlsx sementara harus benar-benar dibuat.');

        // Binder sel bersifat statis di PhpSpreadsheet. Ekspor tadi memasang binder tulis
        // (semua string = teks), jadi kembalikan binder baca bawaan agar angka/tanggal dibaca
        // sebagai angka seperti di Excel.
        Cell::setValueBinder(new DefaultValueBinder());

        try {
            $buku = IOFactory::load($jalur);
        } finally {
            // Excel::download() baru menghapus berkas saat respons dikirim; test tidak
            // mengirim respons, jadi pembersihannya dilakukan di sini.
            @unlink($jalur);
        }

        $this->assertSame(1, $buku->getSheetCount(), 'Satu ekspor APMO = satu lembar.');

        $lembar = $buku->getActiveSheet();
        $kolom = $lembar->getHighestDataColumn();
        $kepala = [];

        for ($indeks = 1; $indeks <= Coordinate::columnIndexFromString($kolom); $indeks++) {
            $nilai = $lembar->getCell(Coordinate::stringFromColumnIndex($indeks) . '1')->getValue();
            $kepala[] = $nilai === null ? null : (string) $nilai;
        }

        return [
            'lembar' => $lembar,
            'nama' => $lembar->getTitle(),
            'kepala' => $kepala,
            'baris' => $lembar->getHighestDataRow(),
            'kolom' => $kolom,
        ];
    }

    /** Seluruh teks sel digabung, untuk uji nilai yang tidak boleh muncul di berkas. */
    private function teksLembar(Worksheet $lembar): string
    {
        $teks = [];

        foreach ($lembar->getRowIterator() as $baris) {
            $sel = $baris->getCellIterator();
            $sel->setIterateOnlyExistingCells(false);

            foreach ($sel as $isi) {
                $teks[] = (string) $isi->getValue();
            }
        }

        return implode('|', $teks);
    }

    /**
     * Nilai satu kolom dari beberapa baris.
     *
     * @return list<mixed>
     */
    private function kolom(Worksheet $lembar, string $huruf, int $dari, int $sampai): array
    {
        $nilai = [];

        for ($baris = $dari; $baris <= $sampai; $baris++) {
            $nilai[] = $lembar->getCell($huruf . $baris)->getValue();
        }

        return $nilai;
    }

    /** Nama berkas dari header Content-Disposition. */
    private function namaBerkas(array $param): string
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', $param));
        $respons->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $respons->baseResponse);

        // Hapus berkas sementara: test tidak mengirim respons, jadi deleteFileAfterSend()
        // belum berjalan.
        @unlink($respons->baseResponse->getFile()->getPathname());

        preg_match('/filename\*?=(?:UTF-8\'\')?["\']?([^";\']+)/i', (string) $respons->headers->get('Content-Disposition'), $cocok);

        $this->assertNotEmpty($cocok[1] ?? '', 'Header Content-Disposition harus menyebut nama berkas .xlsx.');

        return rawurldecode($cocok[1]);
    }

    /**
     * Ambil satu tautan ekspor dari HTML yang benar-benar dirender Livewire.
     *
     * `mentah` adalah nilai atribut href apa adanya di HTML (harus hanya ter-escape sekali),
     * `url` adalah hasil decode yang dikirim browser, `param` adalah query hasil parse.
     *
     * @return array{mentah: string, url: string, param: array<string, string>}
     */
    private function tautanEkspor(string $html, string $level): array
    {
        preg_match_all('/href="([^"]*\/admin\/apmo\/wilayah\/export\?[^"]*)"/', $html, $cocok);

        $this->assertNotEmpty($cocok[1], 'Halaman harus memuat tautan ekspor di atribut href.');

        foreach ($cocok[1] as $mentah) {
            $url = html_entity_decode($mentah, ENT_QUOTES | ENT_HTML5);
            $param = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $param);

            if (($param['level'] ?? null) === $level) {
                return ['mentah' => $mentah, 'url' => $url, 'param' => $param];
            }
        }

        $this->fail('Tautan ekspor level '.$level.' tidak ditemukan di HTML ter-render.');
    }

    /** Buka URL yang diambil dari href hasil render, lalu baca kembali workbook-nya. */
    private function unduhUrl(string $url): array
    {
        $respons = $this->get($url);
        $respons->assertOk();
        $respons->assertHeader('Content-Type', ExportWilayahApmoController::TIPE_MIME);
        $respons->assertHeader('Cache-Control', 'no-store, private');
        $this->assertInstanceOf(BinaryFileResponse::class, $respons->baseResponse);

        return $this->bacaWorkbook($respons->baseResponse);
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
        $arsip = $this->unduh([
            'level' => 'isian',
            'kecamatan' => $this->kecamatanA->id,
            'desa' => $this->desaKembarA->id,
        ]);
        $lembar = $arsip['lembar'];

        // 1 baris kepala + 3 isian, sama dengan angka "Jumlah Isian" desa tersebut.
        $this->assertSame(1 + 3, $arsip['baris'], 'Baris Excel harus = 1 kepala + Jumlah Isian desa itu.');
        $this->assertSame(
            array_column(KolomLaporanApmo::kolomIsian(), 'label'),
            $arsip['kepala'],
            'Judul dan urutan kolom harus persis sama dengan tabel rincian.'
        );
        $this->assertSame('L', $arsip['kolom']);

        $nama = $this->kolom($lembar, 'B', 2, 4);
        $this->assertContains('Responden A Satu', $nama);
        $this->assertContains('Responden A Tiga', $nama);
        $this->assertNotContains('Responden B Satu', $nama, 'Desa bernama kembar tidak boleh tercampur.');
        $this->assertContains('Kabupaten Bandung', $this->kolom($lembar, 'L', 2, 4));
        $this->assertStringNotContainsString('Kelurahan Uji Sepi', $this->teksLembar($lembar), 'Desa lain milik kecamatan sama tidak boleh ikut.');

        // Baris 2 = isian terbaru (Responden A Tiga, 25 th, 175/70), baris 4 = Responden A Satu.
        $this->assertSame('Responden A Tiga', $lembar->getCell('B2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $lembar->getCell('A2')->getDataType(), 'Tanggal harus sel bertanggal, bukan teks.');
        $this->assertSame('d/m/yyyy h:mm', $lembar->getStyle('A2')->getNumberFormat()->getFormatCode());
        $this->assertSame(25, $lembar->getCell('D2')->getValue(), 'Usia ditulis sebagai angka.');
        $this->assertSame(DataType::TYPE_NUMERIC, $lembar->getCell('D2')->getDataType());
        $this->assertSame(22.5, $lembar->getCell('K4')->getValue(), 'IMT 65 kg / 1,70 m = 22,5 sebagai angka.');
        $this->assertSame('Responden A Satu', $lembar->getCell('B4')->getValue());
        $this->assertSame('Wirausaha Responden A Satu', $lembar->getCell('E4')->getValue(), 'Pekerjaan "lainnya" menampakkan teks aslinya.');
        $this->assertSame('L', $lembar->getCell('C2')->getValue(), 'Kolom L/P memakai inisial.');
    }

    public function test_ekspor_rekap_kecamatan_memakai_kolom_dan_baris_yang_tampil(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $jumlah = count($rekap->saringDanUrut($rekap->rekap()['kecamatan'], '', 'nama', 'asc'));

        $arsip = $this->unduh(['level' => 'kecamatan', 'urut' => 'nama', 'arah' => 'asc']);
        $teks = $this->teksLembar($arsip['lembar']);

        $this->assertSame(1 + $jumlah, $arsip['baris'], 'Baris Excel = 1 kepala + seluruh kecamatan.');
        $this->assertSame(array_column(KolomLaporanApmo::kolomKecamatan(), 'label'), $arsip['kepala']);
        $this->assertSame('G', $arsip['kolom']);
        $this->assertStringContainsString('Sudah input', $teks);
        $this->assertStringContainsString('Belum input', $teks);
        $this->assertContains($this->kecamatanA->nama_kecamatan, $this->kolom($arsip['lembar'], 'A', 2, $arsip['baris']));
        $this->assertSame('Rekap Kecamatan', $arsip['nama']);
    }

    public function test_ekspor_desa_per_kecamatan_hanya_memuat_desa_kecamatan_itu(): void
    {
        $arsip = $this->unduh(['level' => 'desa', 'kecamatan' => $this->kecamatanA->id]);
        $nama = $this->kolom($arsip['lembar'], 'A', 2, $arsip['baris']);

        $this->assertSame(1 + 2, $arsip['baris'], 'Hanya 2 desa milik kecamatan A.');
        $this->assertContains($this->namaDesaKembar, $nama);
        $this->assertContains($this->desaKosongA->nama_desa_kelurahan, $nama);
        // Nama sheet dibatasi 31 karakter, jadi periksa awalannya saja.
        $this->assertStringStartsWith('Desa Kecamatan Uji Ekspor A ', $arsip['nama']);

        // Tanpa kecamatan, level desa memuat SELURUH desa sehingga barisnya lebih banyak.
        $semua = $this->unduh(['level' => 'desa']);
        $this->assertGreaterThan($arsip['baris'], $semua['baris']);
    }

    // ------------------------------------------------------------------ duta olahraga

    public function test_duta_hanya_tampil_bila_disetujui_dan_aktif(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $data = $rekap->rekap();

        $barisA = collect($data['desa'])->firstWhere('id', $this->desaKembarA->id);
        $barisB = collect($data['desa'])->firstWhere('id', $this->desaKembarB->id);

        // (a) disetujui + aktif tampil, dan hanya itu.
        $this->assertSame($this->namaDutaA, $barisA['duta']);
        $this->assertSame($this->namaDutaB, $barisB['duta']);

        // (b) menunggu, (c) ditolak, (d) disetujui tapi nonaktif tidak boleh lolos.
        $teksB = implode('|', $barisB['duta']);
        $this->assertStringNotContainsString('Menunggu Uji', $teksB, 'Pendaftaran menunggu tidak boleh tampil.');
        $this->assertStringNotContainsString('Ditolak Uji', $teksB, 'Pendaftaran ditolak tidak boleh tampil.');
        $this->assertStringNotContainsString('Nonaktif Uji', $teksB, 'Duta nonaktif tidak boleh tampil.');

        // Desa tanpa duta yang lolos tetap menghasilkan daftar kosong, bukan null.
        $this->assertSame([], collect($data['desa'])->firstWhere('id', $this->desaKosongA->id)['duta']);
    }

    public function test_duta_dikelompokkan_per_desa_bukan_per_kecamatan(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $data = $rekap->rekap();

        $desaA = $rekap->desaPerKecamatan($data['desa'], $this->kecamatanA->id);
        $desaB = $rekap->desaPerKecamatan($data['desa'], $this->kecamatanB->id);

        $kembarA = collect($desaA)->firstWhere('id', $this->desaKembarA->id);
        $kembarB = collect($desaB)->firstWhere('id', $this->desaKembarB->id);

        // Nama desa sama persis, tetapi dutanya milik desa masing-masing.
        $this->assertSame($this->namaDesaKembar, $kembarA['nama']);
        $this->assertSame($this->namaDesaKembar, $kembarB['nama']);
        $this->assertSame($this->namaDutaA, $kembarA['duta']);
        $this->assertSame($this->namaDutaB, $kembarB['duta']);

        $dutaA = collect($desaA)->flatMap(fn (array $baris) => $baris['duta'])->all();
        $dutaB = collect($desaB)->flatMap(fn (array $baris) => $baris['duta'])->all();

        $this->assertNotContains($this->namaDutaB[0], $dutaA, 'Duta desa kembar B tidak boleh masuk blok kecamatan A.');
        $this->assertNotContains($this->namaDutaB[1], $dutaA);
        $this->assertNotContains($this->namaDutaA[0], $dutaB, 'Duta desa kembar A tidak boleh masuk blok kecamatan B.');
    }

    public function test_layar_menampilkan_duta_terurut_dan_badge_tambahan(): void
    {
        $this->actingAs($this->superAdmin);

        $html = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->html();

        $this->assertStringContainsString('>Duta Olahraga</th>', $html);

        // Dua nama pertama tampil terurut abjad; nama ketiga hanya di badge +1.
        $posisiAhmad = strpos($html, $this->namaDutaA[0]);
        $posisiCitra = strpos($html, $this->namaDutaA[1]);

        $this->assertNotFalse($posisiAhmad);
        $this->assertNotFalse($posisiCitra);
        $this->assertLessThan($posisiCitra, $posisiAhmad, 'Nama duta harus terurut abjad, bukan urutan input.');
        $this->assertStringContainsString('title="Duta lainnya: '.$this->namaDutaA[2].'"', $html);
        $this->assertStringContainsString('>+1</span>', $html);

        // Desa tanpa duta: tanda kosong netral, bukan merah "Belum input".
        $this->assertStringContainsString('title="Belum ada Duta Olahraga aktif">&mdash;</span>', $html);

        // Baris rincian isian sekarang selebar tabel desa (6 kolom); tabel luar tetap 5.
        $this->assertSame(1, substr_count($html, 'colspan="5"'), 'Tabel induk 5 kolom tidak boleh ikut berubah.');
        $this->assertSame(0, substr_count($html, 'colspan="6"'), 'Baris isian baru muncul setelah desa dibuka.');

        $dibuka = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->call('bukaDesa', $this->desaKembarA->id)
            ->html();

        $this->assertSame(1, substr_count($dibuka, 'colspan="6"'));
        $this->assertSame(1, substr_count($dibuka, 'colspan="5"'));
    }

    public function test_ekspor_desa_memuat_kolom_duta_dan_sel_kosong(): void
    {
        $arsip = $this->unduh(['level' => 'desa', 'kecamatan' => $this->kecamatanA->id]);
        $lembar = $arsip['lembar'];

        $this->assertSame(1 + 2, $arsip['baris'], 'Hanya 2 desa milik kecamatan A.');
        $this->assertSame('Duta Olahraga', $arsip['kepala'][3], 'Kolom Duta Olahraga harus ada di posisi yang sama dengan layar.');

        // Urut abjad digabung "; " persis seperti di layar.
        $gabunganA = implode('; ', $this->namaDutaA);
        $this->assertSame($gabunganA, $lembar->getCell('D2')->getValue(), 'Sel duta desa terisi harus memuat semua nama terurut abjad.');

        // Baris 3 = desa tanpa duta: sel kosong (bukan em dash) supaya bisa disaring.
        $this->assertSame('', (string) $lembar->getCell('D3')->getValue());
        $this->assertStringNotContainsString('—', $this->teksLembar($lembar), 'Excel tidak boleh memakai tanda kosong layar.');

        // Regresi lebar: jumlah sel kepala == jumlah definisi kolom, dan baris data terisi penuh.
        $this->assertSame(count(KolomLaporanApmo::kolomDesa()), count($arsip['kepala']));
        $this->assertSame('G', $arsip['kolom']);

        $selBarisDua = 0;

        for ($indeks = 1; $indeks <= 7; $indeks++) {
            if ($lembar->getCell(Coordinate::stringFromColumnIndex($indeks) . '2')->getValue() !== null) {
                $selBarisDua++;
            }
        }

        $this->assertSame(count(KolomLaporanApmo::kolomDesa()), $selBarisDua);

        // Varian seluruh desa memakai kolom dan nilai yang sama.
        $semua = $this->unduh(['level' => 'desa']);
        $this->assertSame('Duta Olahraga', $semua['kepala'][3]);
        $this->assertContains($gabunganA, $this->kolom($semua['lembar'], 'D', 2, $semua['baris']));
    }

    public function test_data_pribadi_duta_tidak_bocor_ke_halaman_maupun_excel(): void
    {
        $this->actingAs($this->superAdmin);

        $html = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->html();

        $arsip = $this->unduh(['level' => 'desa', 'kecamatan' => $this->kecamatanA->id]);
        $teksExcel = $this->teksLembar($arsip['lembar']);

        foreach ($this->piiDuta as $kunci => $nilai) {
            $this->assertStringNotContainsString($nilai, $html, 'Data pribadi '.$kunci.' bocor ke halaman.');
            $this->assertStringNotContainsString($nilai, $teksExcel, 'Data pribadi '.$kunci.' bocor ke Excel.');
        }

        // Nama duta tetap tampil — yang disembunyikan hanya kolom pribadi.
        $this->assertStringContainsString($this->namaDutaA[0], $html);
        $this->assertStringContainsString($this->namaDutaA[0], $teksExcel);
    }

    // ----------------------------------------- ekspor level=duta (bank + nomor rekening)

    /**
     * Bank dan nomor rekening memang ditampilkan, tetapi hanya pada tab/berkas Rekap Duta.
     * Batas untuk telepon, email, dan alamat tetap dijaga uji di atas.
     */
    public function test_ekspor_duta_memakai_kolom_dan_baris_yang_tampil_di_tab_rekap_duta(): void
    {
        $arsip = $this->unduh(['level' => 'duta', 'cari' => $this->namaDesaKembar]);
        $lembar = $arsip['lembar'];

        $this->assertSame('Rekap Duta', $arsip['nama']);
        $this->assertSame(
            ['Desa / Kelurahan', 'Jenis', 'Kecamatan', 'Duta Olahraga', 'Bank', 'No Rekening', 'Jumlah Duta', 'Status'],
            $arsip['kepala'],
        );
        $this->assertSame(count(KolomLaporanApmo::kolomDuta()), count($arsip['kepala']));
        $this->assertSame('H', $arsip['kolom'], 'Berkas duta selebar delapan kolom.');

        $wilayah = $this->kolom($lembar, 'C', 2, $arsip['baris']);
        $duta = $this->kolom($lembar, 'D', 2, $arsip['baris']);
        $bank = $this->kolom($lembar, 'E', 2, $arsip['baris']);
        $rekening = $this->kolom($lembar, 'F', 2, $arsip['baris']);
        $jumlah = $this->kolom($lembar, 'G', 2, $arsip['baris']);
        $status = $this->kolom($lembar, 'H', 2, $arsip['baris']);

        // Dua desa bernama sama, 3 + 2 duta: berkas digambar per duta sehingga desanya berulang.
        $this->assertSame(1 + 5, $arsip['baris']);

        $milikA = array_keys($wilayah, $this->kecamatanA->nama_kecamatan, true);
        $this->assertCount(3, $milikA);
        $this->assertSame($this->namaDutaA, array_map(fn (int $i) => $duta[$i], $milikA), 'Duta se-desa terurut abjad seperti di layar.');
        $this->assertSame([3, 3, 3], array_map(fn (int $i) => (int) $jumlah[$i], $milikA));
        $this->assertSame(['Duta ganda (3)', 'Duta ganda (3)', 'Duta ganda (3)'], array_map(fn (int $i) => $status[$i], $milikA));

        // Rekening menempel pada dutanya sendiri, bukan digabung dalam satu sel.
        $this->assertSame('Bank Uji', $bank[$milikA[0]]);
        $this->assertSame('9000000000001', $rekening[$milikA[0]]);
        $this->assertSame('', (string) $bank[$milikA[1]], 'Duta tanpa bank ditulis kosong, bukan menumpang rekening duta lain.');
        $this->assertSame('', (string) $rekening[$milikA[2]]);
        $this->assertStringNotContainsString('—', $this->teksLembar($lembar), 'Excel tidak boleh memakai tanda kosong layar.');
    }

    public function test_ekspor_duta_menghormati_saringan_status_dan_sama_dengan_layar(): void
    {
        $keduaDesaKembarPunyaDuta = $this->unduh(['level' => 'duta', 'status_duta' => 'tanpa', 'cari' => $this->namaDesaKembar]);
        $this->assertSame(1, $keduaDesaKembarPunyaDuta['baris'], 'Saringan "tanpa" harus menghapus baris duta ganda.');

        $ganda = $this->unduh(['level' => 'duta', 'status_duta' => 'ganda', 'cari' => $this->namaDesaKembar]);
        $this->assertSame(1 + 5, $ganda['baris']);

        // Layar dengan saringan yang sama harus menghasilkan isi berkas yang sama.
        $barisLayar = Livewire::test(ApmoSurveiWilayah::class)
            ->set('tab', 'duta')
            ->set('statusDuta', 'ganda')
            ->set('cari', $this->namaDesaKembar)
            ->viewData('barisDuta');

        $this->assertCount(5, $barisLayar);
        $this->assertSame(
            array_map(fn (array $item) => (string) $item['duta'], $barisLayar),
            array_map('strval', $this->kolom($ganda['lembar'], 'D', 2, $ganda['baris'])),
            'Nama dan urutan baris berkas harus sama dengan tabel di layar.'
        );
        $this->assertSame(
            array_map(fn (array $item) => (string) $item['nomor_rekening'], $barisLayar),
            array_map('strval', $this->kolom($ganda['lembar'], 'F', 2, $ganda['baris'])),
            'Nomor rekening di berkas harus persis yang dibaca layar.'
        );
    }

    public function test_desa_tanpa_duta_tetap_mendapat_satu_baris_kosong_di_berkas_duta(): void
    {
        $arsip = $this->unduh(['level' => 'duta', 'cari' => 'Kelurahan Uji Sepi']);
        $lembar = $arsip['lembar'];

        $this->assertSame(1 + 1, $arsip['baris'], 'Desa tanpa duta harus tetap ada supaya saringan "tanpa" bisa diekspor.');
        $this->assertSame($this->desaKosongA->nama_desa_kelurahan, $lembar->getCell('A2')->getValue());
        $this->assertSame('Kelurahan', $lembar->getCell('B2')->getValue());

        foreach (['D', 'E', 'F'] as $huruf) {
            $this->assertSame('', (string) $lembar->getCell($huruf.'2')->getValue(), 'Sel '.$huruf.' dibiarkan kosong, bukan "—".');
        }

        $this->assertSame(0, (int) $lembar->getCell('G2')->getValue());
        $this->assertSame('Tanpa duta', $lembar->getCell('H2')->getValue());
    }

    public function test_nomor_rekening_duta_berawal_nol_tetap_teks_di_berkas(): void
    {
        $token = Str::upper(Str::random(5));
        $namaDesa = 'Desa Rekening Nol '.$token;

        $desa = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatanA->id,
            'nama_desa_kelurahan' => $namaDesa,
            'slug' => 'desa-rekening-nol-'.Str::lower($token),
            'jenis' => 'desa',
        ]);
        $this->buatDuta($this->kecamatanA, $desa, 'Nol Uji Duta '.$token, [
            'nama_bank' => 'Bank Nol',
            'nomor_rekening' => '0012345678',
        ]);

        $arsip = $this->unduh(['level' => 'duta', 'cari' => $namaDesa]);
        $sel = $arsip['lembar']->getCell('F2');

        $this->assertSame(1 + 1, $arsip['baris']);
        $this->assertIsString($sel->getValue(), 'Nomor rekening tidak boleh ditafsirkan sebagai angka.');
        $this->assertSame('0012345678', $sel->getValue(), 'Nol di depan rekening harus bertahan di Excel.');
        $this->assertSame('Bank Nol', $arsip['lembar']->getCell('E2')->getValue());
        $this->assertSame('1 duta', $arsip['lembar']->getCell('H2')->getValue());
    }

    public function test_ekspor_duta_tidak_memuat_telepon_email_dan_alamat_duta(): void
    {
        $arsip = $this->unduh(['level' => 'duta', 'cari' => $this->namaDesaKembar]);
        $teks = $this->teksLembar($arsip['lembar']);

        $this->assertStringContainsString('Bank Uji', $teks);
        $this->assertStringContainsString('9000000000001', $teks);

        foreach (['nomor_telepon', 'email', 'alamat_domisili'] as $kunci) {
            $this->assertStringNotContainsString($this->piiDuta[$kunci], $teks, $kunci.' ikut ke berkas Rekap Duta.');
        }

        // Pendaftaran yang belum disetujui / ditolak / nonaktif tidak ikut punya baris.
        foreach (['Menunggu Uji', 'Ditolak Uji', 'Nonaktif Uji'] as $nama) {
            $this->assertStringNotContainsString($nama, $teks);
        }
    }

    public function test_duta_dibaca_satu_query_dan_tidak_bertambah_saat_desa_bertambah(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(RekapSurveiApmoWilayah::class)->rekap();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $kueriDuta = collect($log)->filter(fn (array $q) => str_contains($q['query'], 'kormi_duta_olahraga'));

        $this->assertCount(1, $kueriDuta, 'Duta harus dibaca satu query tunggal, bukan N+1 per desa.');

        $sql = $kueriDuta->first()['query'];
        foreach (['nomor_telepon', 'nomor_rekening', 'email', 'alamat_domisili'] as $kolomPribadi) {
            $this->assertStringNotContainsString($kolomPribadi, $sql, 'Query duta tidak boleh memilih kolom pribadi.');
        }

        $sebelum = $this->jumlahQuery(fn () => app(RekapSurveiApmoWilayah::class)->rekap());

        $desaBaru = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatanA->id,
            'nama_desa_kelurahan' => 'Desa Duta Tambahan '.Str::random(4),
            'slug' => 'desa-duta-tambahan-'.Str::lower(Str::random(6)),
            'jenis' => 'desa',
        ]);
        $this->buatDuta($this->kecamatanA, $desaBaru, 'Duta Tambahan Uji');

        $sesudah = $this->jumlahQuery(fn () => app(RekapSurveiApmoWilayah::class)->rekap());

        $this->assertSame($sebelum, $sesudah, 'Jumlah query rekap tidak boleh naik saat desa/duta bertambah.');
        $this->assertGreaterThan(0, $sebelum);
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

        // Saringan status duta tidak ikut ditulis di nama: satu level, beberapa variasi isi.
        $duta = $this->namaBerkas(['level' => 'duta', 'status_duta' => 'ganda']);
        $this->assertMatchesRegularExpression('/^rekap-wilayah-apmo-duta-\d{4}-\d{2}-\d{2}\.xlsx$/', $duta);
    }

    public function test_ekspor_hasil_kosong_tetap_menghasilkan_berkas_valid(): void
    {
        $arsip = $this->unduh([
            'level' => 'kecamatan',
            'cari' => 'wilayah-yang-pasti-tidak-ada-'.Str::random(8),
        ]);

        $this->assertSame(1, $arsip['baris'], 'Tanpa hasil, berkas tetap punya satu baris kepala.');
        $this->assertSame('Kecamatan', $arsip['kepala'][0]);
        $this->assertSame('G', $arsip['kolom'], 'Berkas kosong tetap menyebut lebar seluruh kolom.');
        $this->assertSame('Rekap Kecamatan', $arsip['nama']);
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

        // Pasangan yang tidak sah: desa B bukan anak kecamatan A.
        $salahPasangan = $this->get(route('admin.apmo.wilayah.export', [
            'level' => 'isian',
            'kecamatan' => $this->kecamatanA->id,
            'desa' => $this->desaKembarB->id,
        ]));

        $salahPasangan->assertNotFound();
        $this->assertNotInstanceOf(
            \Symfony\Component\HttpFoundation\StreamedResponse::class,
            $salahPasangan->baseResponse,
            'Tautan basi tidak boleh menghasilkan berkas setengah jadi.'
        );

        // Kecamatan yang tidak ada di data master.
        $asing = $this->get(route('admin.apmo.wilayah.export', [
            'level' => 'desa',
            'kecamatan' => (string) Str::uuid(),
        ]));

        $asing->assertNotFound();
        $this->assertNotInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $asing->baseResponse);
    }

    public function test_ekspor_hanya_untuk_super_admin(): void
    {
        // Peran lain tidak boleh mengunduh berkas, termasuk lewat panggilan langsung.
        $this->actingAs($this->pegiat)
            ->get(route('admin.apmo.wilayah.export', ['level' => 'kecamatan']))
            ->assertForbidden();

        // Tamu (sesudah actingAs di atas diakhiri) diarahkan ke halaman masuk, bukan diberi berkas.
        \Illuminate\Support\Facades\Auth::logout();

        $this->get(route('admin.apmo.wilayah.export', ['level' => 'isian']))
            ->assertRedirect(route('login'));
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
        // Spasi di query bisa di-encode sebagai "+" maupun "%20" tergantung peng-generate URL.
        $this->assertMatchesRegularExpression('/cari=Kelurahan(\+|%20)Uji(\+|%20)Sepi/', $html);
    }

    public function test_kata_pencarian_ekspor_sama_dengan_hasil_saring_di_layar(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $data = $rekap->rekap();
        $cari = 'Kecamatan Uji Ekspor';

        $tampil = count($rekap->saringDanUrut($data['kecamatan'], $cari, 'nama', 'asc'));
        $arsip = $this->unduh(['level' => 'kecamatan', 'cari' => $cari]);

        $this->assertSame(1 + $tampil, $arsip['baris'], 'Berkas harus memuat persis hasil pencarian di layar.');
        $this->assertContains($this->kecamatanA->nama_kecamatan, $this->kolom($arsip['lembar'], 'A', 2, $arsip['baris']));
        $this->assertContains($this->kecamatanB->nama_kecamatan, $this->kolom($arsip['lembar'], 'A', 2, $arsip['baris']));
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

    public function test_teks_isian_yang_mirip_rumus_tetap_teks_di_excel(): void
    {
        // Formula injection: isian survei adalah teks bebas. Teks yang diawali "=, +, -, @"
        // harus tersimpan sebagai teks biasa, bukan rumus yang dijalankan Excel.
        $this->buatIsianKhusus('=1+1', '=2+2', '=HYPERLINK("http://jahat","klik")', 3);
        $this->buatIsianKhusus('+3+3', '@SUM(A1:A2)', '+4+4', 2);
        $this->buatIsianKhusus('-4+4', '-5+6', '-6+7', 1);

        $arsip = $this->unduh([
            'level' => 'isian',
            'kecamatan' => $this->kecamatanA->id,
            'desa' => $this->desaKembarA->id,
        ]);
        $lembar = $arsip['lembar'];

        $this->assertSame(1 + 3 + 3, $arsip['baris']);

        // Urutan tampil = terbaru dulu. Ketiga isian uji dibuat berurutan sehingga yang
        // terakhir dibuat (-4+4) menempati baris 2.
        $uji = [
            ['B2', '-4+4'],
            ['E2', '-6+7'],
            ['L2', '-5+6'],
            ['B3', '+3+3'],
            ['E3', '+4+4'],
            ['L3', '@SUM(A1:A2)'],
            ['B4', '=1+1'],
            ['E4', '=HYPERLINK("http://jahat","klik")'],
            ['L4', '=2+2'],
        ];

        foreach ($uji as [$sel, $nilai]) {
            $this->assertSame($nilai, $lembar->getCell($sel)->getValue(), 'Teks harus utuh di sel '.$sel.'.');
            $this->assertSame(
                DataType::TYPE_STRING,
                $lembar->getCell($sel)->getDataType(),
                'Sel '.$sel.' harus bertipe teks, bukan rumus.'
            );
            $this->assertFalse($lembar->getCell($sel)->isFormula(), 'Sel '.$sel.' tidak boleh menjadi formula.');
        }
    }

    public function test_ekspor_isian_dibaca_per_angkatan_200_bukan_sekaligus(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $wilayah = $rekap->wilayahDariDesa($this->barisDesaUji($rekap->rekap()['desa']));

        $ekspor = new EksporIsianWilayah(
            $rekap->kueriIsian($wilayah['kunci_kecamatan'], $wilayah['kunci_desa'])
                ->orderByDesc('dibuat_pada')
                ->orderByDesc('id'),
            KolomLaporanApmo::kolomIsian(),
            'Isian Uji',
        );

        $this->assertSame(200, $ekspor->chunkSize(), 'Angkatan baca harus 200 baris seperti UKURAN_ANGKATAN.');

        DB::flushQueryLog();
        DB::enableQueryLog();
        Excel::raw($ekspor, TipeExcel::XLSX);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $pilih = collect($log)->filter(fn (array $q) => str_contains($q['query'], 'from `kormi_angket_apmo`'));

        $this->assertNotEmpty($pilih, 'Ekspor isian harus membaca dari kormi_angket_apmo.');

        foreach ($pilih as $kueri) {
            $this->assertMatchesRegularExpression(
                '/limit 200( offset \d+)?$/i',
                $kueri['query'],
                'Setiap query isian harus dibatasi 200 baris, bukan seluruh tabel.'
            );
        }
    }

    public function test_ekspor_mengamankan_nama_lembar_dan_teks_non_ascii(): void
    {
        $ekspor = new EksporRekapWilayah(
            [['nama' => 'Andi "Kemarau" <3> & Co “éè”']],
            [['kunci' => 'nama', 'label' => 'A & B < "a"', 'tipe' => 'teks', 'lebar' => 20]],
            'Uji "Karakter" [1] / ?',
        );

        $berkas = Excel::raw($ekspor, TipeExcel::XLSX);
        $jalur = tempnam(sys_get_temp_dir(), 'kormi-uji-ekspor-');
        file_put_contents($jalur, $berkas);

        Cell::setValueBinder(new DefaultValueBinder());

        try {
            $buku = IOFactory::load($jalur);
        } finally {
            @unlink($jalur);
        }

        $lembar = $buku->getActiveSheet();

        $this->assertSame('A & B < "a"', $lembar->getCell('A1')->getValue());
        $this->assertSame('Andi "Kemarau" <3> & Co “éè”', $lembar->getCell('A2')->getValue(), 'Tanda kutip, kurung, dan non-ASCII harus utuh.');

        // ": \ / ? * [ ]" diganti spasi lalu spasi berlebih dirapikan; tanda kutip tetap sah.
        $this->assertSame('Uji "Karakter" 1', $lembar->getTitle(), 'Karakter terlarang nama sheet dibuang.');
        $this->assertLessThanOrEqual(31, mb_strlen($lembar->getTitle()));
    }

    // ------------------------------------------- D-1: href hasil render (bukan URL kanonik)

    public function test_href_ekspor_ter_escape_sekali_dan_tiap_level_menghasilkan_berkas_benar(): void
    {
        $this->actingAs($this->superAdmin);

        // Level 1: tombol utama muncul tanpa membuka baris apa pun.
        $htmlRekap = Livewire::test(ApmoSurveiWilayah::class)->html();
        $this->assertStringNotContainsString('&amp;amp;', $htmlRekap, 'Tidak boleh ada escape ganda di HTML.');

        $rekap = $this->tautanEkspor($htmlRekap, 'kecamatan');
        $this->assertSame(0, substr_count($rekap['mentah'], '&amp;amp;'));
        $this->assertSame(count($rekap['param']) - 1, substr_count($rekap['mentah'], '&amp;'));
        $this->assertArrayNotHasKey('kecamatan', $rekap['param'], 'Level kecamatan tidak memakai param kecamatan.');
        $this->assertArrayNotHasKey('desa', $rekap['param']);

        // Level 2: tombol "Ekspor daftar desa" setelah kecamatan dibuka.
        $htmlDesa = Livewire::test(ApmoSurveiWilayah::class)->call('bukaKecamatan', $this->kecamatanA->id)->html();
        $this->assertStringNotContainsString('&amp;amp;', $htmlDesa);

        $desa = $this->tautanEkspor($htmlDesa, 'desa');
        $this->assertSame($this->kecamatanA->id, $desa['param']['kecamatan']);
        $this->assertArrayNotHasKey('desa', $desa['param'], 'Level desa memakai kecamatan, bukan desa.');

        $arsipDesa = $this->unduhUrl($desa['url']);
        $this->assertSame(1 + 2, $arsipDesa['baris'], 'Level desa dari href render hanya memuat desa kecamatan itu.');
        $this->assertStringStartsWith('Desa Kecamatan Uji Ekspor A ', $arsipDesa['nama']);

        // Level 3: tombol "Ekspor daftar isian" setelah desa dibuka.
        $htmlIsian = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatanA->id)
            ->call('bukaDesa', $this->desaKembarA->id)
            ->html();
        $this->assertStringNotContainsString('&amp;amp;', $htmlIsian);

        $isian = $this->tautanEkspor($htmlIsian, 'isian');
        $this->assertSame($this->kecamatanA->id, $isian['param']['kecamatan']);
        $this->assertSame($this->desaKembarA->id, $isian['param']['desa']);

        $arsipIsian = $this->unduhUrl($isian['url']);
        $this->assertSame(1 + 3, $arsipIsian['baris'], 'Level isian dari href render tidak boleh 422/seluruh desa.');
        $this->assertStringStartsWith('Isian ', $arsipIsian['nama']);
    }

    public function test_href_ekspor_render_membawa_cari_urut_arah_dari_layar(): void
    {
        $this->actingAs($this->superAdmin);

        $html = Livewire::test(ApmoSurveiWilayah::class)
            ->set('cari', 'Kecamatan Uji Ekspor')
            ->call('urutkan', 'total')
            ->html();

        $tautan = $this->tautanEkspor($html, 'kecamatan');

        $this->assertSame('Kecamatan Uji Ekspor', $tautan['param']['cari']);
        $this->assertSame('total', $tautan['param']['urut']);
        $this->assertSame('desc', $tautan['param']['arah']);
        $this->assertSame(0, substr_count($tautan['mentah'], '&amp;amp;'));

        $arsip = $this->unduhUrl($tautan['url']);

        // Hanya dua kecamatan uji yang cocok kata kunci — bukan 31 kecamatan master.
        $this->assertSame(1 + 2, $arsip['baris'], 'Kata cari dari href render harus menyaring berkas.');
        $this->assertSame(
            [$this->kecamatanA->nama_kecamatan, $this->kecamatanB->nama_kecamatan],
            $this->kolom($arsip['lembar'], 'A', 2, $arsip['baris']),
            'Urutan menurun berdasarkan total harus dibawa dari URL hasil render.'
        );
    }

    // ----------------------------------------- D-2: tab desa menampilkan Duta Olahraga

    public function test_tab_desa_menampilkan_kolom_duta_dengan_render_yang_sama(): void
    {
        $this->actingAs($this->superAdmin);

        $html = Livewire::test(ApmoSurveiWilayah::class)->call('pilihTab', 'desa')->html();

        $this->assertStringContainsString('>Duta Olahraga</th>', $html);
        $this->assertLessThan(
            strpos($html, '>Duta Olahraga</th>'),
            strpos($html, '>Kecamatan</th>'),
            'Kolom Duta harus berada sesudah kolom Kecamatan.'
        );

        // Render sel sama dengan accordion: dua nama terurut abjad + lencana sisa.
        $this->assertStringContainsString($this->namaDutaA[0], $html);
        $this->assertStringContainsString($this->namaDutaA[1], $html);
        $this->assertStringContainsString('title="Duta lainnya: '.$this->namaDutaA[2].'"', $html);
        $this->assertStringContainsString('>+1</span>', $html);

        // Desa tanpa duta memakai em dash bertitle, bukan string kosong.
        $this->assertStringContainsString('title="Belum ada Duta Olahraga aktif">&mdash;</span>', $html);

        // Tabel tab desa kini 6 kolom; baris rincian isian harus melebar penuh.
        $htmlBuka = Livewire::test(ApmoSurveiWilayah::class)
            ->call('pilihTab', 'desa')
            ->call('bukaDesa', $this->desaKembarA->id)
            ->html();

        $this->assertSame(1, substr_count($htmlBuka, 'colspan="6"'));
        $this->assertSame(0, substr_count($htmlBuka, 'colspan="5"'));
    }

    // ------------------------------------------------------------- hardening review

    public function test_batas_isian_terkunci_dari_klien(): void
    {
        $this->actingAs($this->superAdmin);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(ApmoSurveiWilayah::class)->set('batasIsian', 5000);
    }

    public function test_kata_pencarian_dipertahankan_dari_url_dan_dibatasi_seratus_karakter(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::withQueryParams(['cari' => $this->kecamatanA->nama_kecamatan])
            ->test(ApmoSurveiWilayah::class)
            ->assertSet('cari', $this->kecamatanA->nama_kecamatan)
            ->assertSee('Kec. '.$this->kecamatanA->nama_kecamatan)
            ->assertDontSee('Kec. '.$this->kecamatanB->nama_kecamatan);

        // URL panjang dipangkas di mount; batasnya sama dengan validasi ekspor (100 karakter).
        $panjang = str_repeat('kata ', 40);

        Livewire::withQueryParams(['cari' => $panjang])
            ->test(ApmoSurveiWilayah::class)
            ->assertSet('cari', mb_substr($panjang, 0, 100));
    }
}
