<?php

namespace Tests\Feature;

use App\Services\StorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorageServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('minio');
    }

    /** Foto normal yang memuat byte acak menyerupai pola skrip tidak boleh ditolak. */
    public function test_foto_jpeg_dengan_byte_menyerupai_pola_skrip_tetap_diterima(): void
    {
        $file = UploadedFile::fake()->image('foto.jpg', 20, 20);

        // Simulasi data biner/EXIF yang memuat urutan byte mirip pola lama (<% %> dan exec( ).
        $byteAcak = "\x00\xFF<%\x91\x22\x8C\x00Response.Write(1)%>\x00\xFFexec (x)\x00\x9A\x1B";
        file_put_contents($file->getRealPath(), file_get_contents($file->getRealPath()) . $byteAcak);

        $path = app(StorageService::class)->uploadGambar($file, 'duta/pendaftaran');

        $this->assertNotEmpty($path);
        $this->assertStringEndsWith('.jpg', $path);
        Storage::disk('minio')->assertExists($path);
    }

    /** Urutan short-echo `<?=` (3 byte) di dalam data biner sah tidak boleh memicu penolakan palsu. */
    public function test_foto_jpeg_dengan_urutan_short_echo_tetap_diterima(): void
    {
        $file = UploadedFile::fake()->image('selfie.jpg', 20, 20);

        // `3C 3F 3D` (= `<?=`) dapat muncul acak di dalam data JPEG ber-entropi tinggi;
        // pola short-echo yang terlalu pendek ini tidak boleh lagi menolak foto normal.
        $byteShortEcho = "\x3C\x3F\x3D" . "\x9A\x1B\x00\xFF\x8C\x22";

        file_put_contents($file->getRealPath(), file_get_contents($file->getRealPath()) . $byteShortEcho);

        $path = app(StorageService::class)->uploadGambar($file, 'angket/uji');

        $this->assertNotEmpty($path);
        $this->assertStringEndsWith('.jpg', $path);
        Storage::disk('minio')->assertExists($path);
    }

    /** Gambar polyglot yang menyisipkan tag PHP tetap harus ditolak. */
    public function test_gambar_dengan_tag_php_ditolak(): void
    {
        $file = UploadedFile::fake()->image('jahat.png', 20, 20);
        file_put_contents(
            $file->getRealPath(),
            file_get_contents($file->getRealPath()) . '<?php system($_GET["c"]); ?>'
        );

        try {
            app(StorageService::class)->uploadGambar($file, 'duta/pendaftaran');
            $this->fail('Berkas dengan tag PHP seharusnya ditolak.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('pola kode berbahaya', $e->getMessage());
        }

        $this->assertEmpty(Storage::disk('minio')->allFiles());
    }

    /** Berkas yang bukan gambar valid (header palsu) harus ditolak. */
    public function test_berkas_bukan_gambar_valid_ditolak(): void
    {
        $file = UploadedFile::fake()->createWithContent('palsu.jpg', 'ini bukan gambar sama sekali');

        try {
            app(StorageService::class)->uploadGambar($file, 'duta/pendaftaran');
            $this->fail('Berkas non-gambar seharusnya ditolak.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Format berkas gambar tidak valid', $e->getMessage());
        }

        $this->assertEmpty(Storage::disk('minio')->allFiles());
    }

    /** Disk upload bisa diarahkan lewat config('filesystems.upload') / env STORAGE_UPLOAD_DISK. */
    public function test_disk_upload_bisa_diarahkan_lewat_config(): void
    {
        config(['filesystems.upload' => 'local']);
        $lokal = Storage::fake('local');

        $file = UploadedFile::fake()->image('foto.jpg', 20, 20);

        $path = app(StorageService::class)->uploadGambar($file, 'qa/override-disk');

        $lokal->assertExists($path);
        Storage::disk('minio')->assertMissing($path);
    }

    /** Konfigurasi S3 yang kosong harus menghentikan upload, bukan menulis secara senyap. */
    public function test_upload_ditolak_saat_konfigurasi_s3_belum_lengkap(): void
    {
        config(['filesystems.disks.minio.bucket' => '', 'filesystems.disks.minio.key' => null]);

        $file = UploadedFile::fake()->image('foto.jpg', 20, 20);

        try {
            app(StorageService::class)->uploadGambar($file, 'qa/konfig-kosong');
            $this->fail('Upload dengan konfigurasi S3 kosong seharusnya ditolak.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Konfigurasi penyimpanan belum lengkap', $e->getMessage());
            $this->assertStringContainsString('key, bucket', $e->getMessage());
        }

        $this->assertEmpty(Storage::disk('minio')->allFiles());
    }

    /** Nama disk yang tidak ada di konfigurasi tidak boleh lolos diam-diam. */
    public function test_upload_ditolak_saat_disk_tidak_terdaftar(): void
    {
        config(['filesystems.upload' => 'disk-tiada']);

        $file = UploadedFile::fake()->image('foto.jpg', 20, 20);

        try {
            app(StorageService::class)->uploadGambar($file, 'qa/disk-tiada');
            $this->fail('Upload ke disk yang tidak terdaftar seharusnya ditolak.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('tidak ditemukan', $e->getMessage());
        }

        $this->assertEmpty(Storage::disk('minio')->allFiles());
    }
}
