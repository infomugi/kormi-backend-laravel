<?php

namespace Tests\Feature;

use App\Livewire\Frontend\Kormi\Tentang\DutaOlahragaDaftar;
use App\Livewire\Mobile\DaftarDuta;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fokus: sejak pendaftaran Duta Olahraga, "Nama Bank" dan "Nomor Rekening"
 * menjadi isian WAJIB (tujuan transfer honorarium). Uji ini memastikan:
 *  1. langkah 3 tidak bisa dilewati tanpa keduanya (desktop & mobile),
 *  2. submit langsung dari langkah terakhir tetap memvalidasi keduanya,
 *  3. wizard MOBILE benar-benar menampilkan kedua kolom (kalau tidak, pendaftar
 *     via ponsel tidak akan pernah bisa menyelesaikan pendaftaran),
 *  4. pesan kesalahan memakai bahasa Indonesia.
 */
class DutaPendaftaranBankWajibTest extends TestCase
{
    use DatabaseTransactions;

    protected Kecamatan $kecamatan;
    protected DesaKelurahan $desa;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('duta-daftar:127.0.0.1');

        $this->kecamatan = Kecamatan::first() ?? Kecamatan::create([
            'nama_kecamatan' => 'Kecamatan Uji Rekening',
            'slug'           => 'kecamatan-uji-rekening-' . Str::lower(Str::random(6)),
        ]);

        $this->desa = DesaKelurahan::where('kecamatan_id', $this->kecamatan->id)->first()
            ?? DesaKelurahan::create([
                'kecamatan_id'        => $this->kecamatan->id,
                'nama_desa_kelurahan' => 'Desa Uji Rekening',
                'slug'                => 'desa-uji-rekening-' . Str::lower(Str::random(6)),
                'jenis'               => 'desa',
            ]);
    }

    /**
     * Data wizard lengkap TANPA bank/rekening, agar bisa dipakai untuk menguji
     * aturan wajib pada kedua permukaan.
     */
    private function dataTanpaRekening(array $override = []): array
    {
        return array_merge([
            'nama_lengkap'          => 'Duta Rekening ' . Str::random(8),
            'jenis_kelamin'         => 'L',
            'tanggal_lahir'         => '1996-04-12',
            'pendidikan_terakhir'   => 'D4-S1',
            'pekerjaan_profesi'     => 'Penguji Perangkat Lunak',
            'kecamatan_id'          => $this->kecamatan->id,
            'desa_kelurahan_id'     => $this->desa->id,
            'alamat_domisili'       => 'Jl. Uji Rekening No. 7, RT 02 RW 03',
            'nomor_telepon'         => '081298765432',
            'email'                 => 'rekening.uji.' . Str::lower(Str::random(12)) . '@example.test',
            'kategori_duta'         => 'Duta Olahraga Masyarakat',
            'setuju_syarat'         => true,
            'pernyataan_kebenaran'  => true,
            'kata_sandi'            => 'rahasia12345',
            'konfirmasi_kata_sandi' => 'rahasia12345',
        ], $override);
    }

    public function test_langkah_tiga_desktop_menolak_tanpa_bank_dan_rekening(): void
    {
        $data = $this->dataTanpaRekening();

        Livewire::test(DutaOlahragaDaftar::class)
            ->set($data)
            ->set('currentStep', 3)
            ->call('nextStep')
            ->assertHasErrors(['nama_bank' => 'required', 'nomor_rekening' => 'required'])
            ->assertSet('currentStep', 3)
            ->assertSee('Nama bank wajib dipilih sebagai tujuan transfer honorarium.')
            ->assertSee('Nomor rekening wajib diisi sebagai tujuan transfer honorarium.');
    }

    public function test_submit_tetap_menolak_tanpa_bank_dan_rekening(): void
    {
        $data = $this->dataTanpaRekening();

        Livewire::test(DutaOlahragaDaftar::class)
            ->set($data)
            ->set('currentStep', 4)
            ->call('submit')
            ->assertHasErrors(['nama_bank' => 'required', 'nomor_rekening' => 'required'])
            ->assertSet('berhasil', false);

        $this->assertDatabaseMissing('kormi_duta_olahraga', ['email' => $data['email']]);
    }

    public function test_pendaftaran_berhasil_setelah_bank_dan_rekening_diisi(): void
    {
        $data = $this->dataTanpaRekening([
            'nama_bank'      => 'Bank BJB Syariah',
            'nomor_rekening' => '2',
        ]);

        // Nomor rekening terlalu pendek: tetap ditolak oleh aturan digit 6-25.
        Livewire::test(DutaOlahragaDaftar::class)
            ->set($data)
            ->set('currentStep', 3)
            ->call('nextStep')
            ->assertHasErrors(['nomor_rekening' => 'digits_between']);

        $data['nomor_rekening'] = '0987654321';

        Livewire::test(DutaOlahragaDaftar::class)
            ->set($data)
            ->set('currentStep', 4)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('berhasil', true);

        $this->assertDatabaseHas('kormi_duta_olahraga', [
            'email'          => $data['email'],
            'nama_bank'      => 'Bank BJB Syariah',
            'nomor_rekening' => '0987654321',
        ]);
    }

    public function test_wizard_mobile_memperlihatkan_kolom_bank_dan_rekening(): void
    {
        $komponen = Livewire::test(DaftarDuta::class)
            ->set('currentStep', 3)
            ->assertSee('Nama Bank')
            ->assertSee('Nomor Rekening');

        $html = $komponen->html();

        $this->assertStringContainsString('id="m-nama_bank"', $html);
        $this->assertStringContainsString('id="m-nomor_rekening"', $html);
        $this->assertStringContainsString('wire:model="nama_bank"', $html);
        $this->assertStringContainsString('wire:model="nomor_rekening"', $html);
        // Penanda wajib harus tampil di label, bukan hanya di aturan server.
        $this->assertMatchesRegularExpression('/Nama Bank.*<span class="kd-req">/s', $html);
        $this->assertMatchesRegularExpression('/Nomor Rekening.*<span class="kd-req">/s', $html);
    }

    public function test_wizard_mobile_menolak_tanpa_bank_dan_rekening(): void
    {
        $data = $this->dataTanpaRekening();

        Livewire::test(DaftarDuta::class)
            ->set($data)
            ->set('currentStep', 3)
            ->call('nextStep')
            ->assertHasErrors(['nama_bank' => 'required', 'nomor_rekening' => 'required'])
            ->assertSet('currentStep', 3);

        Livewire::test(DaftarDuta::class)
            ->set($data)
            ->set('currentStep', 4)
            ->call('submit')
            ->assertHasErrors(['nama_bank' => 'required', 'nomor_rekening' => 'required'])
            ->assertSet('berhasil', false);

        $this->assertDatabaseMissing('kormi_duta_olahraga', ['email' => $data['email']]);
    }
}
