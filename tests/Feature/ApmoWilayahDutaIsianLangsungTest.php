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
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Isian langsung (inline edit) pada tab "Rekap Duta" halaman /admin/apmo/wilayah: nama duta,
 * nama bank, dan nomor rekening diubah dari sel tabel tanpa membuka halaman Duta.
 *
 * Yang dijaga di sini:
 *   - hanya tiga kolom itu yang bisa ditulis, dan hanya oleh super admin;
 *   - aturan nilainya sama dengan formulir duta (min 3 karakter, bank dari daftar, rekening
 *     6-25 digit) supaya isian langsung tidak bisa memasukkan data yang ditolak DutaKelola;
 *   - hasil sunting langsung terbaca di baris tabel dan di berkas ekspor (layar == berkas);
 *   - nol di depan nomor rekening tidak hilang.
 *
 * DatabaseTransactions: semua fixture dibuat dalam transaksi lalu di-rollback, jadi data demo
 * aman. Nama wilayah memakai token acak agar tidak bertabrakan dengan data master sungguhan.
 */
class ApmoWilayahDutaIsianLangsungTest extends TestCase
{
    use DatabaseTransactions;

    protected Pengguna $superAdmin;

    protected Pengguna $pegiat;

    protected Kecamatan $kecamatan;

    /** Desa dengan dua duta: satu punya bank/rekening, satu kosong. */
    protected DesaKelurahan $desaPenuh;

    protected DesaKelurahan $desaKosong;

    protected DutaOlahraga $dutaAhmad;

    protected DutaOlahraga $dutaCitra;

    protected string $token;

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

        $this->superAdmin = $this->buatPengguna('Super Uji Sunting Duta', $peranSuper->id);
        $this->pegiat = $this->buatPengguna('Pegiat Uji Sunting Duta', $peranPegiat->id);

        $this->token = Str::upper(Str::random(5));

        $this->kecamatan = Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Uji Sunting '.$this->token,
            'slug' => 'kecamatan-uji-sunting-'.Str::lower($this->token),
        ]);

        $this->desaPenuh = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatan->id,
            'nama_desa_kelurahan' => 'Desa Uji Sunting '.$this->token,
            'slug' => 'desa-uji-sunting-'.Str::lower($this->token),
            'jenis' => 'desa',
        ]);

        $this->desaKosong = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatan->id,
            'nama_desa_kelurahan' => 'Kelurahan Uji Sunting Kosong '.$this->token,
            'slug' => 'kelurahan-uji-sunting-kosong-'.Str::lower($this->token),
            'jenis' => 'kelurahan',
        ]);

        // 'Bank Uji' sengaja di luar DutaOlahragaDaftar::DAFTAR_BANK: meniru data import lama
        // yang harus tetap tampil dan tidak hilang dari <select> saat barisnya disunting.
        $this->dutaAhmad = $this->buatDuta(
            'Ahmad Uji Sunting '.$this->token,
            ['nama_bank' => 'Bank Uji', 'nomor_rekening' => '0012345678']
        );
        $this->dutaCitra = $this->buatDuta('Citra Uji Sunting '.$this->token);
    }

    // ------------------------------------------------------------------ fixture

    private function buatPengguna(string $nama, string $peranId): Pengguna
    {
        return Pengguna::create([
            'peran_id' => $peranId,
            'nama_lengkap' => $nama,
            'email' => 'uji.sunting.'.uniqid().'@contoh.id',
            'kata_sandi' => 'rahasia-uji-123',
            'status_aktif' => true,
        ]);
    }

    private function buatDuta(string $nama, array $tambahan = []): DutaOlahraga
    {
        return DutaOlahraga::create(array_merge([
            'kecamatan_id' => $this->kecamatan->id,
            'desa_kelurahan_id' => $this->desaPenuh->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'status_aktif' => true,
            'status_pendaftaran' => DutaOlahraga::STATUS_DISETUJUI,
        ], $tambahan));
    }

    /** Komponen pada tab Rekap Duta, terbatas pada desa uji supaya HTML-nya kecil. */
    private function halamanDuta(): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs($this->superAdmin);

        return Livewire::test(ApmoSurveiWilayah::class)
            ->set('tab', 'duta')
            ->set('cari', 'Uji Sunting '.$this->token);
    }

    /**
     * Sunting satu sel dan kembalikan render hasil panggilan itu.
     *
     * Flash message Livewire terbaca pada render di PERMINTAAN YANG SAMA: banner ikut terkirim
     * pada respons aksi, lalu hilang pada permintaan berikutnya (phpunit.xml memakai
     * SESSION_DRIVER=array, jadi sesi tidak dibawa antar permintaan uji). Pesan hasilnya karena
     * itu dipastikan dari HTML respons panggilan itu sendiri — sekaligus membuktikan banner di
     * view benar-benar menampilkannya.
     */
    private function sunting(string $id, string $field, mixed $nilai): \Livewire\Features\SupportTesting\Testable
    {
        return $this->halamanDuta()->call('updateFieldInline', $id, $field, $nilai);
    }

    /** @return list<array<string, mixed>> */
    private function barisLayar(): array
    {
        return $this->halamanDuta()->viewData('barisDuta');
    }

    /**
     * Buka tautan ekspor sebagai super admin dan baca kembali workbook-nya.
     *
     * @return array{lembar: Worksheet, kepala: list<string|null>, baris: int, kolom: string}
     */
    private function unduh(array $param): array
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', $param));
        $respons->assertOk();

        $jalur = $respons->baseResponse->getFile()->getPathname();
        $this->assertInstanceOf(BinaryFileResponse::class, $respons->baseResponse);

        Cell::setValueBinder(new DefaultValueBinder());

        try {
            $buku = IOFactory::load($jalur);
        } finally {
            @unlink($jalur);
        }

        $lembar = $buku->getActiveSheet();
        $kolom = $lembar->getHighestDataColumn();
        $kepala = [];

        for ($indeks = 1; $indeks <= Coordinate::columnIndexFromString($kolom); $indeks++) {
            $nilai = $lembar->getCell(Coordinate::stringFromColumnIndex($indeks).'1')->getValue();
            $kepala[] = $nilai === null ? null : (string) $nilai;
        }

        return [
            'lembar' => $lembar,
            'kepala' => $kepala,
            'baris' => $lembar->getHighestDataRow(),
            'kolom' => $kolom,
        ];
    }

    /** Seluruh teks sel digabung untuk mencari nilai tertentu di berkas. */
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

    // ------------------------------------------------------------------- tests

    public function test_ubah_nama_duta_tersimpan_dan_barisnya_langsung_mengikut(): void
    {
        $namaBaru = 'Zulaikha Hasil Sunting '.$this->token;

        $halaman = $this->sunting($this->dutaAhmad->id, 'nama_lengkap', $namaBaru);

        $this->assertSame($namaBaru, DutaOlahraga::find($this->dutaAhmad->id)->nama_lengkap);
        $halaman->assertSee('Berhasil mengubah nama duta untuk '.$namaBaru.'.', false);

        // Nama dulu terurut pertama (A...); sesudah diganti menjadi Z ia harus pindah ke akhir
        // supaya terbukti tabel membaca ulang rekap, bukan hanya menulis ke database.
        $duta = collect($this->barisLayar())
            ->where('nama', 'Desa Uji Sunting '.$this->token)
            ->pluck('duta')
            ->all();

        $this->assertSame(['Citra Uji Sunting '.$this->token, $namaBaru], $duta);
        $this->assertStringContainsString($namaBaru, $halaman->html());
    }

    public function test_nama_duta_kosong_dan_terlalu_pendek_ditolak_dengan_bahasa_indonesia(): void
    {
        $this->sunting($this->dutaAhmad->id, 'nama_lengkap', '  ')
            ->assertSee('Nama duta wajib diisi.', false);
        $this->assertSame('Ahmad Uji Sunting '.$this->token, DutaOlahraga::find($this->dutaAhmad->id)->nama_lengkap);

        $this->sunting($this->dutaAhmad->id, 'nama_lengkap', 'Ab')
            ->assertSee('Nama duta minimal 3 karakter.', false);
        $this->assertSame('Ahmad Uji Sunting '.$this->token, $this->dutaAhmad->fresh()->nama_lengkap);
    }

    public function test_ubah_nama_bank_dari_daftar_tersimpan_dan_nilai_luar_daftar_ditolak(): void
    {
        $this->sunting($this->dutaCitra->id, 'nama_bank', 'BNI')
            ->assertSee('Berhasil mengubah nama bank untuk Citra Uji Sunting '.$this->token.'.', false);

        $this->assertSame('BNI', DutaOlahraga::find($this->dutaCitra->id)->nama_bank);

        $this->sunting($this->dutaCitra->id, 'nama_bank', 'Bank Karatan')
            ->assertSee('Bank yang dipilih tidak ada dalam daftar bank.', false);
        $this->assertSame('BNI', DutaOlahraga::find($this->dutaCitra->id)->nama_bank);
    }

    public function test_ubah_nomor_rekening_mempertahankan_nol_di_depan(): void
    {
        $nomor = '0099887766';

        $this->halamanDuta()->call('updateFieldInline', $this->dutaCitra->id, 'nomor_rekening', $nomor);

        $tersimpan = DutaOlahraga::find($this->dutaCitra->id)->nomor_rekening;
        $this->assertIsString($tersimpan);
        $this->assertSame($nomor, $tersimpan, 'Nol di depan tidak boleh hilang seperti angka Excel.');

        $baris = collect($this->barisLayar())->firstWhere('duta_id', $this->dutaCitra->id);
        $this->assertSame($nomor, $baris['nomor_rekening']);
    }

    public function test_nomor_rekening_singkat_atau_berhuruf_ditolak(): void
    {
        $pesan = 'Nomor rekening harus berupa angka 6-25 digit.';

        $this->sunting($this->dutaCitra->id, 'nomor_rekening', '12345')->assertSee($pesan, false);
        $this->sunting($this->dutaCitra->id, 'nomor_rekening', '12AB6789')->assertSee($pesan, false);

        $this->assertNull(DutaOlahraga::find($this->dutaCitra->id)->nomor_rekening);
    }

    public function test_mengosongkan_bank_dan_rekening_menulis_null_bukan_string_kosong(): void
    {
        $this->halamanDuta()
            ->call('updateFieldInline', $this->dutaAhmad->id, 'nama_bank', '')
            ->call('updateFieldInline', $this->dutaAhmad->id, 'nomor_rekening', '');

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertNull($duta->nama_bank);
        $this->assertNull($duta->nomor_rekening);

        $baris = collect($this->barisLayar())->firstWhere('duta_id', $this->dutaAhmad->id);
        $this->assertSame('', $baris['nama_bank']);
        $this->assertSame('', $baris['nomor_rekening']);
        $this->assertSame(2, (int) $baris['jumlah_duta'], 'Mengosongkan rekening tidak boleh menghilangkan dutanya.');
    }

    public function test_bank_lama_di_luar_daftar_tetap_tampil_dan_bisa_disimpan_ulang(): void
    {
        // 'Bank Uji' bukan bagian DutaOlahragaDaftar::DAFTAR_BANK. Nilainya harus tetap terbaca
        // di layar, dan menyimpan ulang pilihan yang sama tidak boleh dianggap perubahan invalid.
        $baris = collect($this->barisLayar())->firstWhere('duta_id', $this->dutaAhmad->id);
        $this->assertSame('Bank Uji', $baris['nama_bank']);

        $halaman = $this->halamanDuta()->call('updateFieldInline', $this->dutaAhmad->id, 'nama_bank', 'Bank Uji');

        $this->assertSame('Bank Uji', DutaOlahraga::find($this->dutaAhmad->id)->nama_bank);
        $this->assertStringNotContainsString('tidak ada dalam daftar bank', $halaman->html());
        $this->assertStringContainsString('Bank Uji', $halaman->html());
    }

    public function test_kolom_duta_lain_dan_id_asing_ditolak_tanpa_mengubah_apapun(): void
    {
        $pesan = 'Kolom duta tersebut tidak bisa diubah dari halaman ini.';

        $this->sunting($this->dutaAhmad->id, 'nomor_telepon', '081234567890')->assertSee($pesan, false);
        $this->assertNull(DutaOlahraga::find($this->dutaAhmad->id)->nomor_telepon);

        $this->sunting($this->dutaAhmad->id, 'status_pendaftaran', 'menunggu')->assertSee($pesan, false);
        $this->assertSame(DutaOlahraga::STATUS_DISETUJUI, DutaOlahraga::find($this->dutaAhmad->id)->status_pendaftaran);

        // Duta yang tidak lagi ada (dihapus dari halaman Duta) tidak boleh menjatuhkan halaman.
        $this->sunting((string) Str::uuid(), 'nama_lengkap', 'Nama Titipan')
            ->assertSee('Data duta itu tidak ditemukan. Muat ulang halaman lalu pilih ulang.', false);
    }

    public function test_bukan_super_admin_ditolak_empat_ratus_tiga(): void
    {
        $this->actingAs($this->pegiat);

        try {
            $halaman = Livewire::test(ApmoSurveiWilayah::class)
                ->set('tab', 'duta')
                ->call('updateFieldInline', $this->dutaAhmad->id, 'nama_bank', 'BCA');

            // Livewire mengubah abort() menjadi respons berstatus, bukan exception yang keluar.
            $halaman->assertStatus(403);
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame('Bank Uji', DutaOlahraga::find($this->dutaAhmad->id)->nama_bank);
    }

    public function test_baris_desa_tanpa_duta_tidak_punya_sel_yang_bisa_disunting(): void
    {
        $html = $this->halamanDuta()->html();

        // Dua baris duta x tiga sel sunting. Baris "Kelurahan Uji Sunting Kosong" (tanpa duta)
        // tidak menambah apa-apa: hanya ada tanda kosongnya.
        $this->assertSame(6, substr_count($html, 'updateFieldInline'));
        $this->assertStringContainsString('Belum ada Duta Olahraga aktif', $html);
    }

    public function test_hasil_sunting_ikut_ke_berkas_ekspor_dan_id_duta_tidak_menjadi_kolom(): void
    {
        $this->halamanDuta()
            ->call('updateFieldInline', $this->dutaAhmad->id, 'nama_bank', 'Bank Mandiri')
            ->call('updateFieldInline', $this->dutaAhmad->id, 'nomor_rekening', '9876543210');

        $arsip = $this->unduh(['level' => 'duta', 'cari' => 'Desa Uji Sunting '.$this->token]);
        $teks = $this->teksLembar($arsip['lembar']);

        $this->assertSame('Rekap Duta', $arsip['lembar']->getTitle());
        $this->assertSame('H', $arsip['kolom'], 'Berkas duta tetap delapan kolom.');
        $this->assertNotContains('Duta ID', $arsip['kepala'], 'Kunci baris untuk isian langsung tidak boleh ikut ke Excel.');
        $this->assertStringContainsString('Bank Mandiri', $teks);
        $this->assertStringContainsString('9876543210', $teks);
        $this->assertStringNotContainsString('Bank Uji', $teks);
    }

    public function test_isian_langsung_tidak_mengubah_jumlah_baris_berkas_duta(): void
    {
        $sebelum = $this->unduh(['level' => 'duta', 'cari' => 'Uji Sunting '.$this->token]);

        $this->halamanDuta()->call('updateFieldInline', $this->dutaAhmad->id, 'nama_lengkap', 'Nama Ganti '.$this->token);

        $sesudah = $this->unduh(['level' => 'duta', 'cari' => 'Uji Sunting '.$this->token]);

        $this->assertSame($sebelum['baris'], $sesudah['baris'], 'Duta tetap satu baris; tidak ada baris ganda.');
        $this->assertStringContainsString('Nama Ganti '.$this->token, $this->teksLembar($sesudah['lembar']));
    }
}
