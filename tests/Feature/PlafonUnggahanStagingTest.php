<?php

namespace Tests\Feature;

use App\Livewire\Backend\Kormi\Event\EventKelola;
use App\Livewire\Backend\Unduhan\UnduhanKelola;
use App\Models\Content\KategoriUnduhan;
use App\Models\Content\Unduhan;
use App\Models\Core\Pengguna;
use App\Support\PenolakanUnggahanStaging;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Garda regresi plafon unggahan sementara (staging) Livewire.
 *
 * config/livewire.php dulu memuat 'rules' => null, sehingga Livewire memakai default
 * ['required','file','max:12288']: berkas 12-50 MB sudah dipotong di endpoint staging
 * meskipun menu Unduhan dan Juknis Cabang menulis "Maksimal 50 MB". Livewire memetakan
 * kunci error "files.0" ke nama properti, jadi @error di x-form.file-upload terisi,
 * tetapi kalimatnya validator bahasa Inggris dan menyebut nama properti mentah.
 *
 * Test ini berjalan lewat Livewire::test()->set(properti, UploadedFile) karena
 * Testable::setProperty() memanggil upload() -> _startUpload -> FileUploadController::
 * validateAndStore -> _uploadErrored: persis jalur browser, bukan validator buatan sendiri.
 * Disk staging saat test adalah fake "tmp-for-tests" (FileUploadConfiguration::disk()),
 * jadi tidak ada berkas puluhan MB yang tertinggal di storage/app/private.
 */
class PlafonUnggahanStagingTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Berkas palsu berukuran $kb kilobyte tanpa menulis byte sungguhan.
     *
     * Illuminate\Http\Testing\FileFactory::create() hanya mencatat sizeToReport, dan staging
     * Livewire membaca ukuran dari meta file sementara (TemporaryUploadedFile::getSize()),
     * jadi aturan max: tetap diuji apa adanya. Versi berrisi 50 MB membuat PHP CLI
     * (memory_limit 128 M) habis sebelum test selesai.
     */
    private function berkas(int $kb, string $nama = 'regulasi.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($nama, $kb);
    }

    /**
     * PDF sungguhan sebesar $kb kilobyte, ditulis bertahap 256 KB per kali tulis.
     *
     * Hanya dipakai test ujung-ke-ujung: StorageService::uploadBerkas() membaca isi berkas
     * lewat finfo, jadi 0 byte akan ditolak sebagai "format tidak didukung", bukan sebagai
     * masalah plafon. Header %PDF membuat libmagic melaporkan application/pdf.
     */
    private function pdfNyata(int $kb, string $nama = 'regulasi.pdf'): UploadedFile
    {
        $aliran = tmpfile();
        $kepala = "%PDF-1.7\n1 0 obj\n<</Type/Catalog/Pages 2 0 R>>\nendobj\n";
        $ekor = "\ntrailer\n<</Root 1 0 R>>\n%%EOF\n";
        $blok = str_repeat('A', 256 * 1024);
        $isian = ($kb * 1024) - strlen($kepala) - strlen($ekor);

        fwrite($aliran, $kepala);
        while ($isian > 0) {
            $potong = min(strlen($blok), $isian);
            fwrite($aliran, substr($blok, 0, $potong));
            $isian -= $potong;
        }
        fwrite($aliran, $ekor);
        rewind($aliran);
        clearstatcache();

        $berkas = new File($nama, $aliran);

        $this->assertSame($kb * 1024, $berkas->getSize(), 'Berkas uji tidak sebesar yang diharapkan.');
        $this->assertSame('application/pdf', $berkas->getMimeType());

        return $berkas;
    }

    public function test_plafon_staging_aktif_sama_dengan_plafon_menu(): void
    {
        $this->assertSame(
            ['required', 'file', 'max:51200'],
            FileUploadConfiguration::rules(),
            'rules() staging bukan lagi default Livewire? Cek UnduhanKelola dan EventKelola.'
        );
        $this->assertSame(51200, PenolakanUnggahanStaging::plafonKB());
        $this->assertSame(50, PenolakanUnggahanStaging::plafonMB());

        // Null di sini berarti Livewire kembali memotong di 12288 KB.
        $this->assertNotNull(config('livewire.temporary_file_upload.rules'));
    }

    /**
     * Staging tidak boleh lagi menjadi langkah yang lebih ketat daripada aturan komponen:
     * kalau ada menu menambah plafon di atas batas staging, berkasnya dipotong sebelum
     * komponen sempat memvalidasi dan pesannya bukan pesan menu.
     */
    public function test_tidak_ada_aturan_komponen_yang_melebihi_plafon_staging(): void
    {
        $plafon = PenolakanUnggahanStaging::plafonKB();
        $akar = dirname(__DIR__, 2);
        $melebihi = [];

        foreach (glob($akar.'/app/Livewire/**/*.php') ?: [] as $file) {
            foreach (file($file) ?: [] as $nomor => $baris) {
                if (! preg_match("/=> '([^']*(?:file|image)[^']*)'/", $baris, $m)) {
                    continue;
                }
                if (! preg_match('/max:(\d+)/', $m[1], $max)) {
                    continue;
                }
                if ((int) $max[1] > $plafon) {
                    $melebihi[] = basename($file).':'.($nomor + 1).' max:'.$max[1];
                }
            }
        }

        $this->assertSame([], $melebihi, 'Aturan komponen melebihi plafon staging ('.$plafon.' KB): '.implode(', ', $melebihi));
    }

    /**
     * Inti perbaikan: 13 MB dulu selalu ditolak staging, sekarang mendarat di properti.
     */
    public function test_berkas_13_mb_lolos_staging_undangan(): void
    {
        $component = Livewire::test(UnduhanKelola::class)
            ->set('mode', 'form')
            ->set('uploadBerkas', $this->berkas(13 * 1024));

        $this->assertNotNull($component->instance()->uploadBerkas, 'Berkas 13 MB seharusnya lolos staging.');
        $component->assertHasNoErrors('uploadBerkas');
        $this->assertSame(
            13 * 1024 * 1024,
            $component->instance()->uploadBerkas->getSize(),
            'Ukuran berkas sementara tidak sama dengan yang dikirim.'
        );
    }

    /** Batas atas termasuk: tepat 51200 KB masih diterima. */
    public function test_berkas_tepat_50_mb_lolos_staging(): void
    {
        Livewire::test(UnduhanKelola::class)
            ->set('mode', 'form')
            ->set('uploadBerkas', $this->berkas(51200))
            ->assertHasNoErrors('uploadBerkas');
    }

    /**
     * Berkas di atas plafon ditolak, kuncinya nama properti (bukan files.0), pesannya
     * bahasa Indonesia, dan benar-benar tampil di HTML formulir.
     */
    public function test_berkas_51_mb_ditolak_dengan_pesan_indonesia_terlihat(): void
    {
        $component = Livewire::test(UnduhanKelola::class)
            ->set('mode', 'form')
            ->set('uploadBerkas', $this->berkas(51 * 1024 + 1));

        $this->assertNull($component->instance()->uploadBerkas, 'Berkas di atas plafon tidak boleh terisi di properti.');
        $component->assertHasErrors(['uploadBerkas']);

        $pesan = $component->errors()->first('uploadBerkas');
        $this->assertStringContainsString('melebihi batas 50 MB', $pesan, 'Pesan staging: '.$pesan);
        $this->assertStringNotContainsString('uploadBerkas', $pesan, 'Nama properti tidak boleh muncul ke pengguna.');
        $this->assertStringNotContainsString('files.0', $pesan, 'Kunci internal staging tidak boleh muncul ke pengguna.');

        $html = (string) $component->html();
        $this->assertStringContainsString('melebihi batas 50 MB', $html, 'Pesan tidak dirender di formulir.');
        $this->assertStringNotContainsString('must not be greater', $html, 'Pesan validator bahasa Inggris bocor ke UI.');
    }

    /** Juknis cabang lomba: menu kedua dengan plafon 50 MB. */
    public function test_juknis_event_13_mb_lolos_dan_51_mb_ditolak_terlihat(): void
    {
        Livewire::test(EventKelola::class)
            ->set('bukaModalCabang', true)
            ->set('uploadJuknis', $this->berkas(13 * 1024))
            ->assertHasNoErrors('uploadJuknis');

        $component = Livewire::test(EventKelola::class)
            ->set('bukaModalCabang', true)
            ->set('uploadJuknis', $this->berkas(60 * 1024));

        $pesan = $component->errors()->first('uploadJuknis');
        $this->assertStringContainsString('melebihi batas 50 MB', $pesan, 'Pesan staging juknis: '.$pesan);
        $this->assertStringContainsString('melebihi batas 50 MB', (string) $component->html());
    }

    /**
     * EventKelola punya plafon lebih kecil per properti (banner 10 MB, logo 5 MB). Pesan
     * staging harus menyebut batas properti tersebut, bukan plafon staging.
     */
    public function test_pesan_staging_banner_mengikuti_batas_properti(): void
    {
        $component = Livewire::test(EventKelola::class)
            ->set('uploadBanner', $this->berkas(60 * 1024));

        $this->assertStringContainsString(
            'melebihi batas 10 MB',
            $component->errors()->first('uploadBanner'),
            'Pesan staging banner: '.$component->errors()->first('uploadBanner')
        );
    }

    /**
     * Dua jalur kegagalan lain yang ditangani helper: kegagalan jaringan (body null) dan
     * penolakan aturan non-ukuran. Tidak boleh ada pesan kosong atau key "files".
     */
    public function test_pesan_helper_untuk_kasus_gagal_lain(): void
    {
        $this->assertStringContainsString(
            'belum berhasil diunggah',
            PenolakanUnggahanStaging::pesan(null)
        );
        $this->assertStringContainsString(
            'belum berhasil diunggah',
            PenolakanUnggahanStaging::pesan('bukan json')
        );
        $this->assertStringContainsString(
            'belum berhasil diunggah',
            PenolakanUnggahanStaging::pesan('{"errors":{"files.0":["The files.0 must be a file."]}}')
        );
        $this->assertSame([], PenolakanUnggahanStaging::pesanMentah(null));
        $this->assertSame(['satu'], PenolakanUnggahanStaging::pesanMentah('{"errors":{"files.0":["satu"]}}'));

        // Penolakan ukuran dari Livewire tetap dipetakan ke properti, bukan ke files.0.
        $component = Livewire::test(UnduhanKelola::class)
            ->set('uploadBerkas', $this->berkas(52 * 1024));
        $this->assertArrayHasKey('uploadBerkas', $component->errors()->toArray());
        $this->assertArrayNotHasKey('files.0', $component->errors()->toArray());
    }

    /**
     * Garda statis: penjaga ukuran di browser harus benar-benar ada dan tidak boleh
     * memikul angka plafon keras. x-form.file-upload dulu punya properti maxSizeMB = 10
     * yang tidak pernah dibaca, jadi teks "Maksimal 50 MB" di menu tidak punya padanan
     * perilaku apa pun.
     */
    public function test_penjaga_ukuran_sisi_klien_ambil_angka_dari_plafon_staging(): void
    {
        $akar = dirname(__DIR__, 2);
        $blade = (string) file_get_contents($akar.'/resources/views/components/form/file-upload.blade.php');

        $this->assertStringContainsString('PenolakanUnggahanStaging::plafonMB()', $blade, 'Default maxSizeMB tidak lagi ikut plafon staging.');
        $this->assertDoesNotMatchRegularExpression("/'maxSizeMB' => \d+/", $blade, 'maxSizeMB tidak boleh angka tetap.');
        $this->assertStringContainsString('file.size > this.plafonByte', $blade, 'Penjaga ukuran sisi klien hilang.');
        $this->assertStringContainsString('if (input) input.value', $blade, 'Input tidak dibersihkan saat berkas ditolak, pilih ulang berkas sama tidak memicu change.');

        // Kedua menu menyebut plafon yang sama dengan yang benar-benar berlaku.
        $unduhan = (string) file_get_contents($akar.'/resources/views/livewire/backend/unduhan/unduhan-kelola.blade.php');
        $event = (string) file_get_contents($akar.'/resources/views/livewire/backend/kormi/event/event-kelola.blade.php');
        $mb = PenolakanUnggahanStaging::plafonMB();

        $this->assertStringContainsString('(Maksimal '.$mb.' MB)', $unduhan, 'Salinan plafon menu Unduhan tidak sama dengan aturan staging.');
        $this->assertStringContainsString(':max-size-m-b="'.$mb.'"', $event, 'Salinan plafon menu Juknis tidak sama dengan aturan staging.');
        $this->assertStringContainsString('Maksimal '.$mb.' MB', $event);

        // x-data komponen ikut dikompilasi Livewire (ExtendBlade), jadi angka plafon harus
        // benar-benar sampai ke HTML, bukan hanya ke file blade.
        $html = (string) Livewire::test(UnduhanKelola::class)->set('mode', 'form')->html();
        $this->assertStringContainsString('plafonByte: '.$mb.' * 1024 * 1024', $html, 'Penjaga ukuran tidak terkompilasi ke HTML.');
        $this->assertStringContainsString('handleFiles($event.target.files, $event.target)', $html);
    }

    /**
     * Bukti ujung ke ujung: berkas 13 MB benar-benar tersimpan lewat simpan(), bukan hanya
     * lolos staging. Bucket asli tidak tersentuh (TestCase mem-fake disk s3).
     */
    public function test_dokumen_13_mb_tersimpan_sampai_disk_penyimpanan(): void
    {
        $admin = Pengguna::where('email', 'admin@kormibdg.id')->first() ?? Pengguna::first();
        $kategori = KategoriUnduhan::first();

        if (! $admin || ! $kategori) {
            $this->markTestSkipped('Tidak ada akun admin atau kategori unduhan pada basis data pengembang.');
        }
        $this->actingAs($admin);
        Storage::fake('minio');

        $judul = 'SK Plafon Staging 13MB '.uniqid();
        $berkas = $this->pdfNyata(13 * 1024, 'sk-plafon-13mb.pdf');

        Livewire::test(UnduhanKelola::class)
            ->call('bukaModalTambah')
            ->set('judul_dokumen', $judul)
            ->set('kategori_id', $kategori->id)
            ->set('uploadBerkas', $berkas)
            ->call('simpan')
            ->assertHasNoErrors();

        $unduhan = Unduhan::where('judul_dokumen', $judul)->first();
        $this->assertNotNull($unduhan, 'Dokumen 13 MB tidak tersimpan.');
        $this->assertSame('PDF', $unduhan->ekstensi_berkas);
        $this->assertStringStartsWith('unduhan/', (string) $unduhan->berkas_path);

        $objek = Storage::disk('minio')->allFiles();
        $this->assertCount(1, $objek);
        $this->assertSame(13 * 1024 * 1024, Storage::disk('minio')->size($objek[0]));
        $this->assertStringEndsWith('.pdf', $objek[0]);

        $peak = memory_get_peak_usage(true);
        Unduhan::find($unduhan->id)?->delete();

        // Informasi untuk operator: uploadBerkas() membaca seluruh berkas ke RAM.
        fwrite(STDERR, PHP_EOL.'[plafon] peak memory setelah unggah 13 MB = '
            .number_format($peak / 1024 / 1024, 1).' MB, limit = '
            .trim((string) ini_get('memory_limit')).PHP_EOL);
    }
}
