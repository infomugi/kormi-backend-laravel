<?php

namespace Tests\Feature;

use App\Livewire\Backend\Kormi\Apmo\ApmoSurveiWilayah;
use App\Models\Core\Pengguna;
use App\Models\Core\Peran;
use App\Models\Kormi\DutaOlahraga;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Modal "Edit Profil Duta" pada tab "Rekap Duta" halaman /admin/apmo/wilayah: satu tombol per
 * baris membuka formulir lengkap (identitas, kontak, wilayah, prestasi, bank, foto) tanpa pindah
 * ke halaman /admin/duta.
 *
 * Yang dijaga di sini:
 *   - modal terisi data duta apa adanya, termasuk nilai lama di luar daftar (bank hasil import);
 *   - simpan menulis banyak kolom sekaligus, tetap super admin only, dan bendera status
 *     (aktif/unggulan/status pendaftaran) TIDAK ikut tersentuh — itu tetap urusan /admin/duta;
 *   - validasi gagal membuat modal tetap terbuka dengan pesan Indonesia (berbeda dengan isian
 *     langsung yang justru tidak boleh melempar exception);
 *   - hasil simpan terbaca di baris tabel DAN di berkas ekspor, dan jumlah kolom berkas tidak
 *     berubah (layar == berkas, 8 kolom);
 *   - nol di depan nomor rekening dan username "@instagram" ditangani seperti formulir duta;
 *   - foto lama baru dihapus setelah foto baru pasti tersimpan.
 *
 * DatabaseTransactions + nama wilayah bertoken acak: fixture rollback, data demo aman.
 */
class ApmoWilayahDutaEditProfilTest extends TestCase
{
    use DatabaseTransactions;

    protected Pengguna $superAdmin;

    protected Pengguna $pegiat;

    protected Kecamatan $kecamatan;

    protected Kecamatan $kecamatanLain;

    protected DesaKelurahan $desaUji;

    protected DesaKelurahan $desaLain;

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

        $this->superAdmin = $this->buatPengguna('Super Uji Edit Profil', $peranSuper->id);
        $this->pegiat = $this->buatPengguna('Pegiat Uji Edit Profil', $peranPegiat->id);

        $this->token = Str::upper(Str::random(5));

        $this->kecamatan = Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Uji Profil '.$this->token,
            'slug' => 'kecamatan-uji-profil-'.Str::lower($this->token),
        ]);

        $this->kecamatanLain = Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Lain Uji Profil '.$this->token,
            'slug' => 'kecamatan-lain-uji-profil-'.Str::lower($this->token),
        ]);

        $this->desaUji = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatan->id,
            'nama_desa_kelurahan' => 'Desa Uji Profil '.$this->token,
            'slug' => 'desa-uji-profil-'.Str::lower($this->token),
            'jenis' => 'desa',
        ]);

        $this->desaLain = DesaKelurahan::create([
            'kecamatan_id' => $this->kecamatanLain->id,
            'nama_desa_kelurahan' => 'Kelurahan Lain Uji Profil '.$this->token,
            'slug' => 'kelurahan-lain-uji-profil-'.Str::lower($this->token),
            'jenis' => 'kelurahan',
        ]);

        // 'Bank Uji' di luar DutaOlahragaDaftar::DAFTAR_BANK + rekening berawal nol: meniru data
        // import lama yang harus tetap bisa dibuka dan disimpan ulang dari modal.
        $this->dutaAhmad = $this->buatDuta('Ahmad Uji Profil '.$this->token, [
            'nama_bank' => 'Bank Uji',
            'nomor_rekening' => '0012345678',
            'foto_url' => 'duta/foto-lama-'.$this->token.'.jpg',
            'kategori_duta' => 'Duta Olahraga Tradisional',
            'tahun_pemilihan' => 2024,
            'gelar_prestasi' => 'Juara 1 Uji Profil',
        ]);

        $this->dutaCitra = $this->buatDuta('Citra Uji Profil '.$this->token);
    }

    // ------------------------------------------------------------------ fixture

    private function buatPengguna(string $nama, string $peranId): Pengguna
    {
        return Pengguna::create([
            'peran_id' => $peranId,
            'nama_lengkap' => $nama,
            'email' => 'uji.profil.'.uniqid().'@contoh.id',
            'kata_sandi' => 'rahasia-uji-123',
            'status_aktif' => true,
        ]);
    }

    private function buatDuta(string $nama, array $tambahan = []): DutaOlahraga
    {
        return DutaOlahraga::create(array_merge([
            'kecamatan_id' => $this->kecamatan->id,
            'desa_kelurahan_id' => $this->desaUji->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'status_aktif' => true,
            'status_unggulan' => false,
            'status_pendaftaran' => DutaOlahraga::STATUS_DISETUJUI,
        ], $tambahan));
    }

    /** Komponen pada tab Rekap Duta, terbatas pada desa uji supaya HTML-nya kecil. */
    private function halamanDuta(): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs($this->superAdmin);

        return Livewire::test(ApmoSurveiWilayah::class)
            ->set('tab', 'duta')
            ->set('cari', 'Uji Profil '.$this->token);
    }

    /** Buka modal untuk satu duta dan kembalikan halaman beserta form-nya. */
    private function bukaModal(string $id): \Livewire\Features\SupportTesting\Testable
    {
        return $this->halamanDuta()->call('bukaFormProfil', $id);
    }

    /**
     * Isi beberapa kolom lalu simpan. Nilai kosong ('') ditulis apa adanya supaya uji bisa
     * memastikan kolom itu berubah jadi null, bukan string kosong.
     *
     * @param  array<string, mixed>  $isian
     */
    private function simpanProfil(string $id, array $isian): \Livewire\Features\SupportTesting\Testable
    {
        $halaman = $this->bukaModal($id);

        foreach ($isian as $kolom => $nilai) {
            $halaman->set($kolom, $nilai);
        }

        return $halaman->call('simpanProfil');
    }

    /** @return list<array<string, mixed>> */
    private function barisLayar(): array
    {
        return $this->halamanDuta()->viewData('barisDuta');
    }

    /**
     * Buka tautan ekspor sebagai super admin dan baca kembali workbook-nya.
     *
     * @return array{lembar: Worksheet, kepala: list<string|null>, kolom: string}
     */
    private function unduh(array $param): array
    {
        $this->actingAs($this->superAdmin);

        $respons = $this->get(route('admin.apmo.wilayah.export', $param));
        $respons->assertOk();

        $jalur = $respons->baseResponse->getFile()->getPathname();

        Cell::setValueBinder(new DefaultValueBinder());

        try {
            $buku = IOFactory::load($jalur);
        } finally {
            @unlink($jalur);
        }

        $lembar = $buku->getActiveSheet();
        $kolom = $lembar->getHighestDataColumn();
        $kepala = [];

        for ($indeks = 1; $indeks <= \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($kolom); $indeks++) {
            $nilai = $lembar->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($indeks).'1')->getValue();
            $kepala[] = $nilai === null ? null : (string) $nilai;
        }

        return ['lembar' => $lembar, 'kepala' => $kepala, 'kolom' => $kolom];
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

    /**
     * Disk "minio" pada .env uji tidak punya kredensial, sehingga StorageService menolak
     * sebelum menulis (bukan karena kode komponen). Ditunjuk ke driver lokal supaya
     * Storage::fake() benar-benar dipakai.
     */
    private function palsukanPenyimpanan(): void
    {
        config(['filesystems.disks.minio.driver' => 'local']);
        Storage::fake('minio');
    }

    // ------------------------------------------------------------------- tests

    public function test_modal_terbuka_terisi_profil_duta_termasuk_bank_lama_dan_rekening_berawal_nol(): void
    {
        $halaman = $this->bukaModal($this->dutaAhmad->id);

        $halaman->assertSet('tampilkanModalProfil', true);
        $halaman->assertSet('profilId', $this->dutaAhmad->id);
        $halaman->assertSet('nama_lengkap', 'Ahmad Uji Profil '.$this->token);
        $halaman->assertSet('nama_bank', 'Bank Uji');
        $halaman->assertSet('nomor_rekening', '0012345678');
        $halaman->assertSet('kategori_duta', 'Duta Olahraga Tradisional');
        $halaman->assertSet('tahun_pemilihan', 2024);
        $halaman->assertSet('desa_kelurahan_id', $this->desaUji->id);
        $halaman->assertSet('foto_url', 'duta/foto-lama-'.$this->token.'.jpg');

        $html = $halaman->html();
        $this->assertStringContainsString('Edit Profil Duta Olahraga', $html);
        $this->assertStringContainsString('Simpan Profil', $html);
        // Bank di luar daftar tetap muncul sebagai pilihan supaya tidak "hilang" saat disimpan.
        $this->assertStringContainsString('value="Bank Uji"', $html);
        $this->assertStringContainsString('Duta Olahraga Tradisional', $html);
    }

    public function test_menyimpan_profil_memperbarui_baris_tabel_dan_berkas_ekspor(): void
    {
        $namaBaru = 'Zulaikha Edit Profil '.$this->token;

        $halaman = $this->simpanProfil($this->dutaAhmad->id, [
            'nama_lengkap' => $namaBaru,
            'jenis_kelamin' => 'P',
            'tempat_lahir' => 'Bandung',
            'tanggal_lahir' => '1998-05-04',
            'pendidikan_terakhir' => 'D4-S1',
            'pekerjaan_profesi' => 'Instruktur Senam',
            'alamat_domisili' => 'Jl. Uji Profil No. 1, Kabupaten Bandung',
            'nomor_telepon' => '081234567890',
            'email' => 'zulaikha@contoh.id',
            'akun_instagram' => '@zulaikha.uji',
            'gelar_prestasi' => 'Juara 1 FORKAB Uji',
            'nama_bank' => 'BNI',
            'nomor_rekening' => '0099887766',
        ]);

        // Modal tertutup dan pesan sukses terbaca pada render permintaan yang sama.
        $halaman->assertSet('tampilkanModalProfil', false);
        $halaman->assertSee('Profil duta '.$namaBaru.' berhasil diperbarui.', false);

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertSame($namaBaru, $duta->nama_lengkap);
        $this->assertSame('P', $duta->jenis_kelamin);
        $this->assertSame('1998-05-04', $duta->tanggal_lahir->format('Y-m-d'));
        $this->assertSame('zulaikha.uji', $duta->akun_instagram, 'Awalan @ harus dibuang seperti formulir duta.');
        $this->assertSame('0099887766', $duta->nomor_rekening);
        $this->assertIsString($duta->nomor_rekening);

        // Baris tabel membaca ulang rekap: nama baru (Z) pindah ke akhir urutan abjad desa itu.
        $duta = collect($this->barisLayar())
            ->where('nama', 'Desa Uji Profil '.$this->token)
            ->pluck('duta')
            ->all();
        $this->assertSame(['Citra Uji Profil '.$this->token, $namaBaru], $duta);

        $arsip = $this->unduh(['level' => 'duta', 'cari' => 'Desa Uji Profil '.$this->token]);
        $teks = $this->teksLembar($arsip['lembar']);

        $this->assertStringContainsString($namaBaru, $teks);
        $this->assertStringContainsString('BNI', $teks);
        $this->assertStringContainsString('0099887766', $teks);
        $this->assertStringNotContainsString('Bank Uji', $teks);
        $this->assertSame('H', $arsip['kolom'], 'Kolom berkas tetap delapan meski layar punya kolom Aksi.');
        $this->assertNotContains('Duta ID', $arsip['kepala']);
        $this->assertNotContains('Aksi', $arsip['kepala']);
    }

    public function test_validasi_gagal_menahan_simpan_dan_modal_tetap_terbuka(): void
    {
        // Nama terlalu pendek.
        $this->simpanProfil($this->dutaAhmad->id, ['nama_lengkap' => 'Ab'])
            ->assertHasErrors(['nama_lengkap'])
            ->assertSee('Nama duta minimal 3 karakter.', false)
            ->assertSet('tampilkanModalProfil', true);
        $this->assertSame('Ahmad Uji Profil '.$this->token, DutaOlahraga::find($this->dutaAhmad->id)->nama_lengkap);

        // Bank di luar daftar (dan bukan nilai yang sudah tersimpan di baris ini).
        $this->simpanProfil($this->dutaAhmad->id, ['nama_bank' => 'Bank Karatan'])
            ->assertHasErrors(['nama_bank'])
            ->assertSee('Bank yang dipilih tidak ada dalam daftar bank.', false);
        $this->assertSame('Bank Uji', DutaOlahraga::find($this->dutaAhmad->id)->nama_bank);

        // Rekening bukan angka 6-25 digit.
        $this->simpanProfil($this->dutaAhmad->id, ['nomor_rekening' => '12AB6789'])
            ->assertHasErrors(['nomor_rekening'])
            ->assertSee('Nomor rekening harus berupa angka 6-25 digit.', false);
        $this->assertSame('0012345678', DutaOlahraga::find($this->dutaAhmad->id)->nomor_rekening);

        // Email dan alamat.
        $this->simpanProfil($this->dutaAhmad->id, ['email' => 'bukan-email', 'alamat_domisili' => 'Jl. Short'])
            ->assertHasErrors(['email', 'alamat_domisili'])
            ->assertSee('Format email tidak valid.', false);
        $this->assertNull(DutaOlahraga::find($this->dutaAhmad->id)->email);

        // Tahun di luar rentang input number (bisa terjadi lewat isian manual/URL).
        $this->simpanProfil($this->dutaAhmad->id, ['tahun_pemilihan' => 1998])
            ->assertHasErrors(['tahun_pemilihan'])
            ->assertSee('Tahun pemilihan tidak boleh sebelum 2020.', false);
        $this->assertSame(2024, (int) DutaOlahraga::find($this->dutaAhmad->id)->tahun_pemilihan);
    }

    public function test_nama_bank_yang_sudah_terpasang_tetap_diterima_walau_di_luar_daftar(): void
    {
        // Nilai lama tidak boleh dianggap perubahan invalid: hanya kolom telepon yang diganti.
        $this->simpanProfil($this->dutaAhmad->id, ['nomor_telepon' => '082211334455'])
            ->assertHasNoErrors()
            ->assertSet('tampilkanModalProfil', false);

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertSame('Bank Uji', $duta->nama_bank);
        $this->assertSame('0012345678', $duta->nomor_rekening);
        $this->assertSame('082211334455', $duta->nomor_telepon);
    }

    public function test_mengosongkan_kolom_bertulisan_menulis_null_bukan_string_kosong(): void
    {
        $this->simpanProfil($this->dutaAhmad->id, [
            'nomor_rekening' => '',
            'gelar_prestasi' => '',
            'tempat_lahir' => '',
        ])->assertHasNoErrors();

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertNull($duta->nomor_rekening);
        $this->assertNull($duta->gelar_prestasi);
        $this->assertNull($duta->tempat_lahir);

        $baris = collect($this->barisLayar())->firstWhere('duta_id', $this->dutaAhmad->id);
        $this->assertSame('', $baris['nomor_rekening']);
        $this->assertSame(2, (int) $baris['jumlah_duta'], 'Mengosongkan rekening tidak boleh menghilangkan dutanya.');
    }

    public function test_pindah_kecamatan_kosongkan_desa_dan_desa_luar_kecamatan_ditolak(): void
    {
        $halaman = $this->bukaModal($this->dutaAhmad->id)
            ->set('kecamatan_id', $this->kecamatanLain->id);

        // Pilihan desa lama bukan anak kecamatan baru, jadi harus dikosongkan.
        $halaman->assertSet('desa_kelurahan_id', '');

        // Dipaksa lewat payload (di luar UI): desa kecamatan lama tetap tertolak.
        $halaman->set('desa_kelurahan_id', $this->desaUji->id)
            ->call('simpanProfil')
            ->assertHasErrors(['desa_kelurahan_id'])
            ->assertSee('Desa/kelurahan tersebut bukan bagian kecamatan yang dipilih.', false)
            ->assertSet('tampilkanModalProfil', true);

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertSame($this->kecamatan->id, $duta->kecamatan_id, 'Simpan yang gagal tidak menulis apa pun.');
        $this->assertSame($this->desaUji->id, $duta->desa_kelurahan_id);

        // Desa yang benar-benar anak kecamatan baru diterima.
        $this->bukaModal($this->dutaAhmad->id)
            ->set('kecamatan_id', $this->kecamatanLain->id)
            ->set('desa_kelurahan_id', $this->desaLain->id)
            ->call('simpanProfil')
            ->assertHasNoErrors();

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertSame($this->kecamatanLain->id, $duta->kecamatan_id);
        $this->assertSame($this->desaLain->id, $duta->desa_kelurahan_id);
    }

    public function test_bendera_status_tidak_ikut_berubah_dari_modal(): void
    {
        DutaOlahraga::find($this->dutaCitra->id)->update([
            'status_aktif' => false,
            'status_unggulan' => true,
            'status_pendaftaran' => DutaOlahraga::STATUS_MENUNGGU,
        ]);

        $this->simpanProfil($this->dutaCitra->id, ['nama_lengkap' => 'Citra Ganti '.$this->token])
            ->assertHasNoErrors();

        $duta = DutaOlahraga::find($this->dutaCitra->id);
        $this->assertFalse((bool) $duta->status_aktif);
        $this->assertTrue((bool) $duta->status_unggulan);
        $this->assertSame(DutaOlahraga::STATUS_MENUNGGU, $duta->status_pendaftaran);
    }

    public function test_mengganti_foto_menghapus_berkas_lama_setelah_yang_baru_tersimpan(): void
    {
        $this->palsukanPenyimpanan();
        Storage::disk('minio')->put('duta/foto-lama-'.$this->token.'.jpg', 'foto lama');

        $lama = 'duta/foto-lama-'.$this->token.'.jpg';
        $halaman = $this->bukaModal($this->dutaAhmad->id)
            ->set('uploadFotoDuta', UploadedFile::fake()->image('foto-baru.jpg', 600, 800))
            ->call('simpanProfil');

        $halaman->assertHasNoErrors('uploadFotoDuta')->assertSet('tampilkanModalProfil', false);

        $baru = DutaOlahraga::find($this->dutaAhmad->id)->foto_url;
        $this->assertNotSame($lama, $baru);
        Storage::disk('minio')->assertExists($baru);
        Storage::disk('minio')->assertMissing($lama);
    }

    public function test_unggahan_bukan_gambar_ditolak_dan_foto_lama_pertahankan(): void
    {
        $this->palsukanPenyimpanan();
        Storage::disk('minio')->put('duta/foto-lama-'.$this->token.'.jpg', 'foto lama');

        $lama = 'duta/foto-lama-'.$this->token.'.jpg';

        $this->bukaModal($this->dutaAhmad->id)
            ->set('uploadFotoDuta', UploadedFile::fake()->create('catatan.txt', 20, 'text/plain'))
            ->call('simpanProfil')
            ->assertHasErrors(['uploadFotoDuta'])
            ->assertSee('Format foto harus JPG, JPEG, PNG, atau WEBP.', false)
            ->assertSet('tampilkanModalProfil', true);

        $this->assertSame($lama, DutaOlahraga::find($this->dutaAhmad->id)->foto_url);
        Storage::disk('minio')->assertExists($lama);
    }

    public function test_tanpa_unggahan_foto_tetap_tidak_berubah(): void
    {
        $this->simpanProfil($this->dutaAhmad->id, ['pekerjaan_profesi' => 'Wiraswasta'])
            ->assertHasNoErrors();

        $this->assertSame(
            'duta/foto-lama-'.$this->token.'.jpg',
            DutaOlahraga::find($this->dutaAhmad->id)->foto_url
        );
    }

    public function test_duta_yang_hilang_ditangani_dengan_pesan_tanpa_menjatuhkan_halaman(): void
    {
        // Id tidak dikenal saat modal dibuka.
        $this->halamanDuta()
            ->call('bukaFormProfil', (string) Str::uuid())
            ->assertSee('Data duta itu tidak ditemukan. Muat ulang halaman lalu pilih ulang.', false)
            ->assertSet('tampilkanModalProfil', false);

        // Dihapus setelah modal terbuka (halaman lain), lalu pengguna menekan Simpan.
        $halaman = $this->bukaModal($this->dutaAhmad->id);
        DutaOlahraga::find($this->dutaAhmad->id)->delete();

        $halaman->call('simpanProfil')
            ->assertSee('Data duta itu tidak ditemukan. Muat ulang halaman lalu pilih ulang.', false)
            ->assertSet('tampilkanModalProfil', false)
            ->assertSet('profilId', null);
    }

    public function test_bukan_super_admin_ditolak_empat_ratus_tiga(): void
    {
        $coba = function (string $aksi) {
            $this->actingAs($this->pegiat);

            try {
                Livewire::test(ApmoSurveiWilayah::class)
                    ->set('tab', 'duta')
                    ->set('profilId', $this->dutaAhmad->id)
                    ->set('nama_lengkap', 'Nama Titipan')
                    ->set('nama_bank', 'BCA')
                    ->call($aksi)
                    ->assertStatus(403);
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        };

        // bukaFormProfil butuh id duta; simpanProfil memakai id yang sudah ada di form.
        $this->actingAs($this->pegiat);

        try {
            Livewire::test(ApmoSurveiWilayah::class)
                ->set('tab', 'duta')
                ->call('bukaFormProfil', $this->dutaAhmad->id)
                ->assertStatus(403);
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $coba('simpanProfil');

        $duta = DutaOlahraga::find($this->dutaAhmad->id);
        $this->assertSame('Ahmad Uji Profil '.$this->token, $duta->nama_lengkap);
        $this->assertSame('Bank Uji', $duta->nama_bank);
    }

    public function test_modal_tidak_menambah_sel_isian_langsung_dan_tombol_hanya_ada_untuk_baris_berduta(): void
    {
        // Enam sel isian langsung (2 baris duta x 3 kolom) tetap enam; baris tanpa duta hanya
        // punya tanda kosong, tidak punya tombol Edit Profil.
        $html = $this->halamanDuta()->html();

        $this->assertSame(6, substr_count($html, 'updateFieldInline'));
        $this->assertSame(2, substr_count($html, 'bukaFormProfil'));
        $this->assertStringNotContainsString('Edit Profil Duta Olahraga', $html, 'Modal dirender hanya saat dibuka.');
    }

    public function test_pindah_tab_menutup_modal_dan_kosongkan_form(): void
    {
        $this->bukaModal($this->dutaAhmad->id)
            ->call('pilihTab', 'kecamatan')
            ->assertSet('tampilkanModalProfil', false)
            ->assertSet('nama_lengkap', '')
            ->assertSet('nomor_rekening', '')
            ->assertSet('foto_url', '')
            ->assertSet('profilId', null);
    }
}
