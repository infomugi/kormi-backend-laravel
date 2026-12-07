<?php

namespace Tests\Feature;

use App\Livewire\Backend\Kormi\Apmo\ApmoSurveiWilayah;
use App\Models\Core\Pengguna;
use App\Models\Core\Peran;
use App\Models\Kormi\AngketApmo;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\DataLaporanApmoPdf;
use App\Support\KolomLaporanApmo;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Tombol unduh PDF per isian di daftar level-3 /admin/apmo/wilayah.
 *
 * Berkas admin wajib identik dengan PDF akun Duta. Perbandingan dilakukan setelah menormalkan
 * dua bagian PDF yang memang berubah di setiap render (CreationDate dan /ID), lalu membandingkan
 * sha256 isi lainnya.
 *
 * Baseline non-regresi Duta (diambil manual sebelum controller diekstrak, isian demo
 * a3524d87-fb46-49e3-a632-932896c16a44, waktu beku 2026-12-07 09:30 Asia/Jakarta):
 *   sebelum refactor = 25e9a70dd32b871017ad591dda1f537c5adbaef9220908bbf838a78fa7f02d79
 *   sesudah refactor = hash yang sama
 */
class AdminApmoIsianPdfTest extends TestCase
{
    use DatabaseTransactions;

    protected Pengguna $superAdmin;

    protected Pengguna $pemilik;

    protected Pengguna $pegiat;

    protected Pengguna $adminKorcam;

    protected Kecamatan $kecamatan;

    protected DesaKelurahan $desa;

    protected AngketApmo $isian;

    protected AngketApmo $isianYatim;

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

        $peranKorcam = Peran::firstOrCreate(
            ['slug' => 'admin-korcam'],
            ['nama_peran' => 'Admin KORCAM', 'deskripsi' => 'Administrator kecamatan']
        );

        $this->superAdmin = $this->buatPengguna('Super Uji PDF Isian', $peranSuper->id);
        $this->pemilik = $this->buatPengguna('Pemilik Uji PDF Isian', $peranPegiat->id);
        $this->pegiat = $this->buatPengguna('Pegiat Uji PDF Isian', $peranPegiat->id);
        $this->adminKorcam = $this->buatPengguna('Korcam Uji PDF Isian', $peranKorcam->id);

        $token = Str::upper(Str::random(5));

        $this->kecamatan = Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Uji PDF '.$token,
            'slug' => 'kecamatan-uji-pdf-'.Str::lower($token),
        ]);

        $this->desa = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatan->id,
            'nama_desa_kelurahan' => 'Desa Uji PDF '.$token,
            'slug' => 'desa-uji-pdf-'.Str::lower($token),
            'jenis' => 'desa',
        ]);

        $this->isian = $this->buatIsian($this->pemilik, 'Pemilik Uji PDF Isian');
        $this->isianYatim = $this->buatIsian(null, 'Responden Tanpa Akun');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function buatPengguna(string $nama, string $peranId): Pengguna
    {
        return Pengguna::create([
            'peran_id' => $peranId,
            'nama_lengkap' => $nama,
            'email' => 'uji.pdf.isian.'.uniqid().'@contoh.id',
            'kata_sandi' => 'rahasia-uji-123',
            'status_aktif' => true,
        ]);
    }

    private function buatIsian(?Pengguna $pengguna, string $nama): AngketApmo
    {
        $isian = AngketApmo::create([
            'pengguna_id' => $pengguna?->id,
            'nama_lengkap' => $nama,
            'usia' => 31,
            'jenis_kelamin' => 'pria',
            'tinggi_badan' => 170,
            'berat_badan' => 70,
            'alamat' => 'Jl. Uji PDF Isian',
            'kecamatan' => $this->kecamatan->nama_kecamatan,
            'desa' => $this->desa->nama_desa_kelurahan,
            'kabupaten_kota' => 'Kabupaten Bandung',
            'pekerjaan' => 'pegawai_swasta',
            'melakukan_olahraga' => true,
            'frekuensi_sedang' => '3',
            'durasi_sedang_jam' => 1,
            'durasi_sedang_menit' => 0,
            'cabang_olahraga' => 'bulutangkis',
            'tujuan_olahraga' => 'kesehatan',
            'jalur_olahraga' => 'sendiri',
            'pernah_malas' => 'pernah',
            'duduk_jam' => 2,
            'duduk_menit' => 30,
            'fasilitas_olahraga' => 'memadai',
        ]);

        // dibuat_pada adalah CREATED_AT dan tidak ada di $fillable, jadi tidak bisa lewat
        // create(); set langsung supaya tanggal berkas deterministik.
        $isian->dibuat_pada = Carbon::create(2026, 11, 20, 9, 30, 0, 'Asia/Jakarta');
        $isian->save();

        return $isian;
    }

    /**
     * Sinergi waktu tampilan "Dicetak pada" dan tanggal isi. DomPDF menulis CreationDate dan /ID
     * dari sumber di luar Carbon, jadi keduanya dinormalkan sebelum dibandingkan.
     */
    private function sidik(string $pdf): string
    {
        $pdf = preg_replace('/\/CreationDate\s*\([^)]*\)/', '/CreationDate (D:00000000000000+00\'00\')', $pdf);
        $pdf = preg_replace('/\/ModDate\s*\([^)]*\)/', '/ModDate (D:00000000000000+00\'00\')', $pdf);
        $pdf = preg_replace('/\/ID\s*\[[^\]]*\]/', '/ID [<0><0>]', $pdf);

        return hash('sha256', $pdf);
    }

    private function bekuWaktu(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 30, 0, 'Asia/Jakarta'));
    }

    /** PDF Duta milik pemilik isian. */
    private function pdfDuta(): Response
    {
        $this->actingAs($this->pemilik);
        $respons = $this->get(route('mobile.laporan.pdf', $this->isian));
        $respons->assertOk();

        return $respons->baseResponse;
    }

    // ----------------------------------------------------------- 1. identitas berkas

    public function test_pdf_admin_identik_byte_demi_byte_dengan_pdf_duta(): void
    {
        $this->bekuWaktu();

        $this->actingAs($this->pemilik);
        $duta = $this->get(route('mobile.laporan.pdf', $this->isian));
        $duta->assertOk();

        $this->actingAs($this->superAdmin);
        $admin = $this->get(route('admin.apmo.wilayah.isian.pdf', $this->isian));
        $admin->assertOk();

        $this->assertSame(
            $duta->headers->get('Content-Disposition'),
            $admin->headers->get('Content-Disposition'),
            'Nama berkas admin harus sama dengan berkas Duta.'
        );
        $this->assertSame($duta->headers->get('Content-Type'), $admin->headers->get('Content-Type'));
        $this->assertSame($this->sidik($duta->getContent()), $this->sidik($admin->getContent()));
    }

    // ------------------------- 1b. identitas dengan foto bukti (bucket dev kosong, jadi difake)

    /**
     * Requirement "sama persis" menyebut foto bukti secara eksplisit, sehingga identitas juga
     * dibuktikan untuk isian BERFOTO. Foto ditulis ke disk upload (TestCase sudah menukar disk
     * s3/minio dengan fake lokal), lalu dibandingkan dua hal:
     *   - PDF admin vs PDF Duta: hash isi harus sama;
     *   - PDF berfoto vs PDF tanpa foto pada isian yang sama: harus BERBEDA dan lebih besar,
     *     plus jumlah objek gambar DCTDecode > 0. Tanpa kontrol ini test bisa lolos padahal foto
     *     sebenarnya tidak pernah tertempel.
     */
    public function test_pdf_admin_identik_dengan_pdf_duta_untuk_isian_berfoto(): void
    {
        $binerFoto = $this->buatJpgUji();
        $jalurFoto = 'angket/uji/foto-pdf-'.Str::lower(Str::random(10)).'.jpg';

        Storage::disk((string) config('filesystems.upload', 'minio'))->put($jalurFoto, $binerFoto);

        $isian = $this->isian;
        $isian->foto_bukti = $jalurFoto;
        $isian->save();

        $data = app(DataLaporanApmoPdf::class)->data($isian, $this->pemilik->nama_lengkap);

        $this->assertIsString($data['foto'], 'Foto harus terbaca dari disk; nilai null membuat test ini vakum.');
        $this->assertStringStartsWith('data:image/jpeg;base64,', $data['foto']);
        $this->assertStringContainsString(base64_encode($binerFoto), $data['foto']);

        $this->bekuWaktu();
        $duta = $this->actingAs($this->pemilik)->get(route('mobile.laporan.pdf', $isian));
        $duta->assertOk();

        // Kontrol tanpa foto pada isian yang sama.
        $isian->foto_bukti = null;
        $isian->save();
        $this->bekuWaktu();
        $tanpaFoto = $this->actingAs($this->pemilik)->get(route('mobile.laporan.pdf', $isian));
        $tanpaFoto->assertOk();

        $isian->foto_bukti = $jalurFoto;
        $isian->save();

        $this->bekuWaktu();
        $admin = $this->actingAs($this->superAdmin)->get(route('admin.apmo.wilayah.isian.pdf', $isian));
        $admin->assertOk();

        $pdfDuta = $duta->getContent();
        $pdfAdmin = $admin->getContent();
        $pdfKosong = $tanpaFoto->getContent();

        $this->assertSame($this->sidik($pdfDuta), $this->sidik($pdfAdmin), 'Berkas admin harus identik dengan berkas Duta walau isian punya foto.');
        $this->assertSame($duta->headers->get('Content-Disposition'), $admin->headers->get('Content-Disposition'));
        $this->assertSame(strlen($pdfDuta), strlen($pdfAdmin));

        $this->assertNotSame($this->sidik($pdfKosong), $this->sidik($pdfAdmin), 'Foto harus mengubah berkas.');
        $this->assertGreaterThan(strlen($pdfKosong), strlen($pdfAdmin), 'Berkas berfoto harus lebih besar daripada tanpa foto.');
        $this->assertGreaterThan(0, substr_count($pdfAdmin, '/DCTDecode'), 'Foto harus tertempel sebagai objek gambar JPEG.');
        $this->assertSame(substr_count($pdfDuta, '/DCTDecode'), substr_count($pdfAdmin, '/DCTDecode'));
    }

    /**
     * JPEG uji dibuat dengan GD (ekstensi ada di dev maupun Dockerfile produksi). Bila GD
     * ternyata tidak tersedia, test dilarang lolos tanpa membuktikan apa pun.
     */
    private function buatJpgUji(): string
    {
        if (! function_exists('imagejpeg')) {
            $this->fail('Ekstensi GD tidak tersedia sehingga uji foto tidak dapat membuktikan penempelan gambar.');
        }

        $kanvas = imagecreatetruecolor(240, 180);

        // Pola deterministik: warna latar + kotak, supaya byte-nya identik di setiap render.
        imagefilledrectangle($kanvas, 0, 0, 239, 179, imagecolorallocate($kanvas, 226, 232, 240));
        imagefilledrectangle($kanvas, 40, 30, 200, 150, imagecolorallocate($kanvas, 30, 64, 175));

        ob_start();
        imagejpeg($kanvas, null, 85);
        $biner = (string) ob_get_clean();
        imagedestroy($kanvas);

        $this->assertStringStartsWith("\xFF\xD8\xFF", $biner, 'Fixture harus berupa JPEG sungguhan.');
        $this->assertGreaterThan(1000, strlen($biner));

        return $biner;
    }

    // ------------------------------------------------- 2. non-regresi Duta (refactor)

    /**
     * Sebelum controller diekstrak, hash PDF Duta isian demo diambil manual
     * (25e9a70d...2d79) dan hash itu tetap sama sesudah refactor. Di test ini, jalur controller
     * Duta dibandingkan dengan render langsung dari kontrak DataLaporanApmoPdf + opsi yang sama;
     * keduanya harus identik dan stabil pada dua render terpisah.
     */
    public function test_pdf_duta_stabil_dan_memakai_kontrak_data_yang_sama_setelah_refactor(): void
    {
        $this->bekuWaktu();

        $lewatRute = $this->pdfDuta()->getContent();
        $this->bekuWaktu();
        $ulang = $this->pdfDuta()->getContent();

        $langsung = Pdf::loadView(
            'pdf.apmo.laporan',
            app(DataLaporanApmoPdf::class)->data($this->isian, $this->pemilik->nama_lengkap)
        )
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', true)
            ->setOption('isPhpEnabled', true)
            ->setOption('defaultFont', 'DejaVu Sans')
            ->output();

        $this->assertSame($this->sidik($lewatRute), $this->sidik($ulang));
        $this->assertSame($this->sidik($lewatRute), $this->sidik($langsung));
    }

    // ----------------------------------------------------------------- 3. hak akses

    public function test_hanya_super_admin_yang_dapat_mengunduh_pdf_admin(): void
    {
        $url = route('admin.apmo.wilayah.isian.pdf', $this->isian);

        // Tamu diarahkan ke login, bukan diberi berkas.
        $this->get($url)->assertRedirect('/login');

        $this->actingAs($this->pegiat)->get($url)->assertForbidden();
        $this->actingAs($this->adminKorcam)->get($url)->assertForbidden();

        $respons = $this->actingAs($this->superAdmin)->get($url);

        $respons->assertOk();
        $respons->assertHeader('Content-Type', 'application/pdf');
        $respons->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF', $respons->getContent());

        $disposisi = (string) $respons->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposisi);
        $this->assertStringContainsString('Laporan-Survey-APMO-pemilik-uji-pdf-isian-2026-11-20.pdf', $disposisi);
    }

    // ------------------------------------------------- 4. isian yatim + id tak dikenal

    public function test_isian_tanpa_akun_tetap_bisa_diunduh_dan_dicetak_tanpa_nama_akun(): void
    {
        $this->actingAs($this->superAdmin);

        $this->get(route('admin.apmo.wilayah.isian.pdf', $this->isianYatim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $data = app(DataLaporanApmoPdf::class)->data($this->isianYatim, $this->isianYatim->pengguna?->nama_lengkap);

        $this->assertNull($data['dicetakOleh'], 'Isian yatim tidak punya nama akun untuk kolom Dicetak oleh.');

        $html = view('pdf.apmo.laporan', $data)->render();

        $this->assertSame(
            1,
            preg_match('/Dicetak oleh,<\/td>.*?<td class="nama" style="text-align: right;">—<\/td>/s', $html),
            'Kolom Dicetak oleh harus berisi tanda kosong untuk isian tanpa akun.'
        );
    }

    public function test_id_isian_yang_tidak_dikenal_menghasilkan_404(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('admin.apmo.wilayah.isian.pdf', ['isian' => (string) Str::uuid()]))
            ->assertNotFound();
    }

    // ------------------------------------------------------- 5. tombol di daftar level-3

    public function test_daftar_isian_level_tiga_memuat_tombol_pdf_per_baris(): void
    {
        $this->actingAs($this->superAdmin);

        $html = Livewire::test(ApmoSurveiWilayah::class)
            ->call('bukaKecamatan', $this->kecamatan->id)
            ->call('bukaDesa', $this->desa->id)
            ->html();

        $this->assertStringContainsString('>Aksi</th>', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html, 'Href hasil render tidak boleh ter-escape ganda.');

        $urlPemilik = route('admin.apmo.wilayah.isian.pdf', $this->isian);
        $urlYatim = route('admin.apmo.wilayah.isian.pdf', $this->isianYatim);

        $this->assertSame(1, substr_count($html, 'href="'.$urlPemilik.'"'), 'Baris isian pemilik harus punya satu tautan PDF pada atribut href.');
        $this->assertSame(1, substr_count($html, 'href="'.$urlYatim.'"'), 'Baris isian yatim harus tetap bisa diunduh lewat href.');
        $this->assertStringContainsString('data-lucide="file-down"', $html);
        $this->assertSame(2, preg_match_all('/>\s*PDF\s*<\/span>/', $html), 'Setiap baris memakai label PDF.');
    }

    public function test_daftar_isian_membawa_id_isian_untuk_tautan(): void
    {
        $rekap = app(RekapSurveiApmoWilayah::class);
        $barisDesa = collect($rekap->rekap()['desa'])->firstWhere('id', $this->desa->id);

        $this->assertNotNull($barisDesa);

        $daftar = $rekap->daftarIsian($rekap->wilayahDariDesa($barisDesa));

        $this->assertCount(2, $daftar['baris']);
        $this->assertArrayHasKey('id', $daftar['baris'][0]);
        $this->assertContains(
            $this->isian->id,
            array_column($daftar['baris'], 'id'),
            'Id isian dari daftar harus sama dengan id model untuk route-model binding.'
        );
    }

    // ------------------------------------------------ 6. surface mobile tidak berubah

    public function test_halaman_mobile_tidak_memuat_tombol_pdf_admin(): void
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('mobile.apmo.wilayah'));
        $respons->assertOk();

        $html = $respons->getContent();

        $this->assertStringNotContainsString('admin.apmo.wilayah.isian.pdf', $html);
        $this->assertStringNotContainsString('/admin/apmo/wilayah/isian/', $html);
        $this->assertStringNotContainsString('>Aksi</th>', $html);
    }

    // ------------------------------------------------------ 7. ekspor Excel tidak berubah

    public function test_ekspor_isian_tetap_dua_belas_kolom_tanpa_kolom_aksi(): void
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', [
            'level' => 'isian',
            'kecamatan' => $this->kecamatan->id,
            'desa' => $this->desa->id,
        ]));

        $respons->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $respons->baseResponse);

        $jalur = $respons->baseResponse->getFile()->getPathname();
        $this->assertFileExists($jalur);

        Cell::setValueBinder(new DefaultValueBinder());

        try {
            $buku = IOFactory::load($jalur);
        } finally {
            @unlink($jalur);
        }

        $lembar = $buku->getActiveSheet();
        $kolomTertinggi = $lembar->getHighestDataColumn();

        $kepala = [];

        for ($kolom = 1; $kolom <= 13; $kolom++) {
            $kepala[] = $lembar->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($kolom).'1')->getValue();
        }

        $this->assertSame(12, count(KolomLaporanApmo::kolomIsian()));
        $this->assertSame('L', $kolomTertinggi, 'Berkas isian harus tetap 12 kolom (A-L).');
        $this->assertSame(array_column(KolomLaporanApmo::kolomIsian(), 'label'), array_slice($kepala, 0, 12));
        $this->assertNull($kepala[12], 'Tidak boleh ada kolom tambahan, termasuk Aksi.');
        $this->assertNotContains('Aksi', $kepala);
        $this->assertSame(1 + 2, $lembar->getHighestDataRow(), 'Satu kepala + dua isian desa uji.');
    }
}
