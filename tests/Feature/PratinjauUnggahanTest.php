<?php

namespace Tests\Feature;

use App\Livewire\Backend\Pengaturan\PengaturanKelola;
use App\Services\StorageService;
use App\Support\BerkasKonten;
use App\Support\PratinjauUnggahan;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Regresi F-1 (pratinjau ICO tidak 500) dan F-2 (rutin konten berita hanya menerima raster,
 * ditolak sebelum ada objek ditulis). Bucket asli tidak tersentuh: TestCase mem-fake disk s3.
 */
class PratinjauUnggahanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('minio');
    }

    /** ICO 16x16 BMP riil (dibungkus header ikon), MIME = image/vnd.microsoft.icon. */
    protected function berkasIco(): UploadedFile
    {
        $size = 16;
        $dib = pack('VllvvVVllVV', 40, $size, $size * 2, 1, 32, 0, $size * $size * 4, 0, 0, 0, 0);
        $pixels = '';
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $pixels .= (($x + $y) % 2 === 0) ? "\x00\xff\x00\x00" : "\x00\x99\xff\x00";
            }
        }
        for ($y = 0; $y < $size; $y++) {
            $pixels .= "\x00\x00\x00\x00";
        }
        $entry = pack('CCCCvvVV', $size, $size, 0, 0, 1, 32, strlen($dib) + strlen($pixels), 22);
        $isi = pack('vvv', 0, 1, 1) . $entry . $dib . $pixels;

        $jalur = tempnam(sys_get_temp_dir(), 'qa-ico') . '.ico';
        file_put_contents($jalur, $isi);

        // createWithContent mempertahankan nama (dibaca Livewire) DAN isi biner .ico asli,
        // jadi sniffing MIME dan rule mimes: diuji seperti berkas sungguhan dari browser.
        return UploadedFile::fake()->createWithContent('favicon-kormi.ico', $isi);
    }

    public function test_ico_terdaftar_sebagai_mimetype_dan_preview_mime(): void
    {
        $ico = $this->berkasIco();

        // MIME yang dilaporkan untuk berkas ICO sah (browser, libmagic, maupun guesser
        // PHP) semuanya harus dipetakan StorageService ke ekstensi "ico".
        $this->assertContains($ico->getMimeType(), [
            'image/vnd.microsoft.icon', 'image/x-icon', 'image/x-ico', 'application/ico',
        ]);
        $this->assertSame('ico', StorageService::ekstensiKunciGambar($ico->getMimeType()));
        $this->assertContains('ico', config('livewire.temporary_file_upload.preview_mimes'));
        $this->assertSame('ico', $ico->guessExtension());
    }

    /**
     * F-1 butir 4: rule "mimes:...ico" pada PengaturanKelola harus benar-benar lolos
     * untuk berkas .ico nyata. Kalau ini gagal, itu temuan (bukan alasan mengganti
     * kebijakan menjadi "favicon harus PNG").
     */
    public function test_rule_mimes_menerima_ico_nyata(): void
    {
        $validator = Validator::make(
            ['favicon' => $this->berkasIco()],
            ['favicon' => 'nullable|file|mimes:jpg,jpeg,png,webp,ico,svg|max:2048']
        );

        $this->assertFalse($validator->fails(), 'Error: '.implode('; ', $validator->errors()->all()));
    }

    /**
     * F-1: memilih favicon .ico tidak boleh menjatuhkan render Livewire.
     * Sebelum perbaikan, blade memanggil temporaryUrl() tanpa penjagaan -> 500.
     */
    public function test_favicon_ico_dipilih_tanpa_exception(): void
    {
        $component = Livewire::test(PengaturanKelola::class)
            ->set('tabAktif', 'branding')
            ->set('uploadFavicon', $this->berkasIco());

        $upload = $component->instance()->uploadFavicon;
        $this->assertNotNull($upload, 'Livewire seharusnya menyimpan berkas sementara.');
        $this->assertTrue(
            $upload->isPreviewable(),
            'Favicon .ico harus ada di preview_mimes agar pratinjau tidak melempar FileNotPreviewableException.'
        );

        // Render harus berhasil dan benar-benar masuk ke cabang <img> (bukan chip nama
        // berkas). URL sementara tidak dibandingkan persis karena signed URL lokal
        // memakai cache key acak setiap panggilan.
        $html = (string) $component->html();
        $this->assertNotNull(PratinjauUnggahan::url($upload));
        $this->assertStringContainsString('/preview-file/', $html, 'Tag <img> pratinjau favicon tidak dirender.');
        $this->assertStringNotContainsString('favicon-kormi.ico', $html, 'Fallback chip nama berkas tidak boleh dipakai bila .ico bisa dipratinjau.');
    }

    /**
     * F-1 defense-in-depth: helper pratinjau mengembalikan null (bukan melempar) untuk
     * berkas yang tidak bisa dipratinjau, meski configurasi preview_mimes diubah.
     */
    public function test_helper_pratinjau_tidak_melempar(): void
    {
        config(['livewire.temporary_file_upload.preview_mimes' => ['png']]);

        $component = Livewire::test(PengaturanKelola::class)
            ->set('tabAktif', 'branding')
            ->set('uploadFavicon', $this->berkasIco());

        $upload = $component->instance()->uploadFavicon;

        $this->assertNotNull($upload, 'Livewire seharusnya menyimpan file sementara.');
        $this->assertNull(PratinjauUnggahan::url($upload));
        $this->assertNotSame('', PratinjauUnggahan::nama($upload));
        $this->assertNull(PratinjauUnggahan::url(null));
        $this->assertNull(PratinjauUnggahan::url('bukan-file'));
        $this->assertNull(PratinjauUnggahan::url(['array']));
    }

    /**
     * F-2: SVG untuk konten artikel ditolak sebelum ada objek ditulis, pesan Indonesia,
     * dan daftar raster yang diterima sama dengan allowlist serve /berkas.
     */
    public function test_rutin_konten_berita_menolak_svg_sebelum_menulis_objek(): void
    {
        $admin = \App\Models\Core\Pengguna::where('email', 'admin@kormibdg.id')->first() ?? \App\Models\Core\Pengguna::first();
        if (! $admin) {
            $this->markTestSkipped('Tidak ada akun admin pada basis data pengembang.');
        }
        $this->actingAs($admin);

        $svg = UploadedFile::fake()->createWithContent('grafis.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 4"><rect width="4" height="4"/></svg>');

        // Editor berita mengirim fetch dengan Accept: application/json (resources/js/app.js).
        $respons = $this->withHeaders(['Accept' => 'application/json'])
            ->post('/admin/berita/upload-foto-konten', ['foto' => $svg]);

        $respons->assertStatus(422);
        $json = $respons->json();
        $this->assertIsArray($json);
        $this->assertArrayNotHasKey('path', $json, 'Balasan sukses tidak boleh muncul untuk SVG.');
        $this->assertArrayNotHasKey('url', $json);
        $pesan = $json['message'] ?? ($json['errors']['foto'][0] ?? '');
        $this->assertNotSame('', $pesan, 'Balasan 422 harus membawa pesan untuk pengguna.');
        $this->assertMatchesRegularExpression('/[A-Za-zÀ-ÿ]{3}/', $pesan);
        $this->assertStringNotContainsString('The foto', $pesan, 'Pesan validator bahasa Inggris bocor ke UI.');
        $this->assertSame([], Storage::disk('minio')->allFiles(), 'Rutin tidak boleh menulis objek apa pun.');
    }

    /** F-2: raster tetap diterima dan path embed memakai /berkas/{key}. */
    public function test_rutin_konten_berita_menerima_png(): void
    {
        $admin = \App\Models\Core\Pengguna::where('email', 'admin@kormibdg.id')->first() ?? \App\Models\Core\Pengguna::first();
        if (! $admin) {
            $this->markTestSkipped('Tidak ada akun admin pada basis data pengembang.');
        }
        $this->actingAs($admin);

        $respons = $this->withHeaders(['Accept' => 'application/json'])->post('/admin/berita/upload-foto-konten', [
            'foto' => UploadedFile::fake()->image('foto-artikel.png', 40, 30),
        ]);

        $respons->assertOk();
        $json = $respons->json();
        $this->assertTrue($json['success']);
        $this->assertStringStartsWith('berita/konten/', $json['path']);
        $this->assertSame(BerkasKonten::pathEmbed($json['path']), $json['url']);
        $this->assertStringStartsWith('/berkas/', $json['url']);
        $this->assertStringNotContainsString('X-Amz-Signature', $json['url']);

        $files = Storage::disk('minio')->allFiles();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.png', $files[0]);
    }

    /** Konstanta: umur cache redirect harus selalu lebih pendek dari umur signed URL. */
    public function test_umur_cache_lebih_pendek_dari_umur_tanda_tangan(): void
    {
        $this->assertLessThan(BerkasKonten::UMUR_TANDA_TANGAN_MENIT * 60, BerkasKonten::UMUR_CACHE_DETIK);
        $this->assertSame(['jpg', 'jpeg', 'png', 'webp', 'gif'], BerkasKonten::EKSTENSI_DIIZINKAN);
    }

    /** M-1: kunci raster harus dikenali StorageService sebagai ekstensi yang bisa disajikan. */
    public function test_ekstensi_kunci_gambar_selaras_dengan_allowlist(): void
    {
        $this->assertSame('jpg', StorageService::ekstensiKunciGambar('image/jpeg'));
        $this->assertSame('png', StorageService::ekstensiKunciGambar('image/png'));
        $this->assertSame('svg', StorageService::ekstensiKunciGambar('image/svg+xml'));
        $this->assertNull(StorageService::ekstensiKunciGambar('application/pdf'));
        $this->assertNull(StorageService::ekstensiKunciGambar(null));
    }
}
