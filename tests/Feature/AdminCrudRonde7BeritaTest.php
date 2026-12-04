<?php

namespace Tests\Feature;

use App\Livewire\Backend\Berita\BeritaForm;
use App\Livewire\Backend\Berita\BeritaKelola;
use App\Models\Content\Berita;
use App\Models\Content\KategoriBerita;
use App\Models\Core\Pengguna;
use App\Services\StorageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ronde 7 — perbaikan fungsi hapus & CRUD di /admin/berita.
 *
 * Temuan yang diunci di sini:
 * BER-4  hapus memakai findOrFail -> klik kedua / snapshot basi = HTTP 500, spinner
 *        berhenti dan seluruh aksi komponen ikut mati (kelihatan "ngefreeze").
 * BER-5  model Berita disimpan di properti publik (pratinjauBerita) -> Livewire
 *        meng-hydrate ulang baris yang sudah hilang pada permintaan berikutnya (pola M-11).
 * BER-6  hapus & bulk delete memanggil MinIO secara sinkron; satu permintaan ke endpoint
 *        yang tidak menjawab terukur menahan request 95 detik, dan session driver "file"
 *        mengunci satu sesi per pengguna sehingga seluruh tab admin membeku.
 * BER-7  BeritaForm masih memakai rand(100,999) untuk slug -> tetap bisa menabrak index
 *        UNIQUE media_berita.slug (baris di tempat sampah tidak terlihat).
 * BER-8  berkas gambar ikut terhapus saat baris hanya di-soft-delete -> restore kehilangan gambar.
 */
class AdminCrudRonde7BeritaTest extends TestCase
{
    use DatabaseTransactions;

    private string $token;

    private $kategori;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'qa7'.Str::lower(Str::random(8));
        $this->admin = Pengguna::where('email', 'admin@kormibdg.id')->first()
            ?? Pengguna::where('email', 'superadmin@kormibdg.id')->first()
            ?? Pengguna::firstOrFail();
        $this->actingAs($this->admin);
        $this->kategori = KategoriBerita::firstOrFail();
    }

    private function buatBerita(string $judul, string $gambar = 'https://example.test/contoh.jpg'): Berita
    {
        return Berita::create([
            'id' => (string) Str::uuid(),
            'judul' => $judul,
            'slug' => Str::slug($judul),
            'kategori_id' => $this->kategori->id,
            'penulis_id' => $this->admin->id,
            'ringkasan' => 'Ringkasan berita uji ronde tujuh '.$this->token.'.',
            'isi_konten' => 'Isi konten berita uji ronde tujuh yang panjangnya lebih dari sepuluh karakter.',
            'gambar_utama' => $gambar,
            'status_publikasi' => 'published',
            'status_unggulan' => false,
            'jumlah_dilihat' => 0,
            'tanggal_publikasi' => now(),
        ]);
    }

    private function pesan(): string
    {
        return (string) session('pesan');
    }

    // =========================================================================
    // BER-4 — hapus bertahap tidak boleh 500 saat baris sudah hilang
    // =========================================================================

    public function test_ber4_rutek_modal_hapus_berjalan_lengkap(): void
    {
        $berita = $this->buatBerita('Berita Uji '.$this->token);

        Livewire::test(BeritaKelola::class)
            ->call('konfirmasiHapus', $berita->id)
            ->assertSet('tampilkanModalHapus', true)
            ->assertSet('hapusJudul', $berita->judul)
            ->call('prosesHapus')
            ->assertSet('tampilkanModalHapus', false)
            ->assertSet('hapusId', null)
            ->assertHasNoErrors();

        $this->assertNotNull(Berita::withTrashed()->find($berita->id), 'Artikel hanya dipindah ke tempat sampah.');
        $this->assertNull(Berita::find($berita->id), 'Artikel tidak boleh lagi muncul di daftar.');

        // Copy flash dibaca lewat pemanggilan langsung: flash yang ditulis di dalam
        // sub-request Livewire tidak selalu terbaca dari sisi test (pola Ronde 6).
        $lain = $this->buatBerita('Berita Copy Hapus '.$this->token);
        Livewire::test(BeritaKelola::class)->instance()->hapus($lain->id);
        $this->assertStringContainsString('tempat sampah', $this->pesan());
    }

    public function test_ber4_klik_hapus_kedua_kali_tidak_meledak(): void
    {
        $berita = $this->buatBerita('Berita Klik Dua '.$this->token);

        $komp = Livewire::test(BeritaKelola::class)
            ->call('konfirmasiHapus', $berita->id)
            ->call('prosesHapus')
            ->call('konfirmasiHapus', $berita->id)
            ->assertSet('tampilkanModalHapus', false)
            ->call('prosesHapus')
            ->assertHasNoErrors();

        $komp->instance()->konfirmasiHapus($berita->id);
        $this->assertStringContainsString('sudah tidak ada', $this->pesan());
    }

    public function test_ber4_aksi_lain_pada_id_basi_tidak_meledak(): void
    {
        $idLayangan = (string) Str::uuid();

        // Satu komponen, banyak klik — persis seperti tab yang snapshot-nya sudah basi.
        Livewire::test(BeritaKelola::class)
            ->call('toggleUnggulan', $idLayangan)
            ->call('toggleStatus', $idLayangan)
            ->call('duplikatBerita', $idLayangan)
            ->call('bukaModalPratinjau', $idLayangan)
            ->call('konfirmasiHapus', $idLayangan)
            ->call('prosesHapus')
            ->call('updateFieldInline', $idLayangan, 'judul', 'Judul baru yang panjangnya aman')
            ->assertHasNoErrors()
            ->assertSet('tampilkanModalHapus', false)
            ->assertSet('tampilkanModalPratinjau', false);

        $ini = Berita::where('judul', 'Judul baru yang panjangnya aman')->exists();
        $this->assertFalse($ini);

        $instance = Livewire::test(BeritaKelola::class)->instance();
        $instance->updateFieldInline($idLayangan, 'judul', 'Judul baru yang panjangnya aman');
        $this->assertStringContainsString('sudah tidak ada', $this->pesan());
    }

    // =========================================================================
    // BER-5 — snapshot tidak boleh menahan objek model
    // =========================================================================

    public function test_ber5_berita_kelola_tidak_menyimpan_model_di_properti_publik(): void
    {
        $isi = (string) file_get_contents(base_path('app/Livewire/Backend/Berita/BeritaKelola.php'));

        $this->assertDoesNotMatchRegularExpression(
            '/public\s+\?Berita\s+\$|public\s+Berita\s+\$/',
            $isi,
            'Properti publik bertipe model membuat hydrate gagal saat barisnya dihapus tab lain.'
        );
    }

    public function test_ber5_modal_pratinjau_tetap_bisa_ditutup_setelah_barisnya_hilang(): void
    {
        $berita = $this->buatBerita('Berita Pratinjau '.$this->token);

        $komp = Livewire::test(BeritaKelola::class)
            ->call('bukaModalPratinjau', $berita->id)
            ->assertSet('tampilkanModalPratinjau', true)
            ->assertSee('Pratinjau');

        $berita->forceDelete();

        $komp->call('tutupModalPratinjau')->assertSet('tampilkanModalPratinjau', false);
        $komp->call('toggleUnggulan', 'tidak-ada')->assertHasNoErrors();
    }

    // =========================================================================
    // BER-6 + BER-8 — jalur hapus tidak menyentuh penyimpanan
    // =========================================================================

    public function test_ber6_hapus_tidak_menghapus_objek_di_bucket(): void
    {
        $path = 'berita/'.$this->token.'.png';
        Storage::disk('minio')->put($path, 'png-palsu');

        $berita = $this->buatBerita('Berita Berkas Tetap '.$this->token, $path);

        Livewire::test(BeritaKelola::class)->call('hapus', $berita->id);

        $ini = Berita::withTrashed()->find($berita->id);

        $this->assertNotNull($ini);
        $this->assertSame($path, $ini->gambar_utama, 'Jalur soft-delete tidak boleh mengubah kolom gambar.');
        $this->assertTrue(
            Storage::disk('minio')->exists($path),
            'Berkas gambar harus tetap ada supaya restore tidak kehilangan gambar (BER-8).'
        );
    }

    public function test_ber6_bulk_hapus_menghapus_semua_tanpa_panggilan_penyimpanan(): void
    {
        $path1 = 'berita/'.$this->token.'-1.png';
        $path2 = 'berita/'.$this->token.'-2.png';
        Storage::disk('minio')->put($path1, 'png-1');
        Storage::disk('minio')->put($path2, 'png-2');

        $b1 = $this->buatBerita('Berita Bulk 1 '.$this->token, $path1);
        $b2 = $this->buatBerita('Berita Bulk 2 '.$this->token, $path2);

        $mulai = microtime(true);
        Livewire::test(BeritaKelola::class)
            ->set('selectedBerita', [$b1->id, $b2->id])
            ->call('bulkDelete')
            ->assertSet('selectedBerita', [])
            ->assertHasNoErrors();
        $durasi = microtime(true) - $mulai;

        $this->assertTrue(Berita::withTrashed()->find($b1->id)->trashed());
        $this->assertTrue(Berita::withTrashed()->find($b2->id)->trashed());
        $this->assertTrue(Storage::disk('minio')->exists($path1));
        $this->assertTrue(Storage::disk('minio')->exists($path2));
        $this->assertLessThan(5.0, $durasi, 'Bulk hapus harus selesai sebagai satu operasi database.');
    }

    // =========================================================================
    // BER-7 / BER-8 — formulir berita
    // =========================================================================

    public function test_ber7_form_tambah_tidak_menabrak_slug_baris_di_tempat_sampah(): void
    {
        $berita = $this->buatBerita('Berita Kembar '.$this->token, 'berita/'.$this->token.'.png');
        $slugAsli = $berita->slug;
        $berita->delete();

        Livewire::test(BeritaForm::class)
            ->set('judul', 'Berita Kembar '.$this->token)
            ->set('slug', $slugAsli)
            ->set('kategori_id', $this->kategori->id)
            ->set('ringkasan', 'Ringkasan berita uji ronde tujuh dari formulir.')
            ->set('isi_konten', 'Isi konten berita uji ronde tujuh yang panjangnya lebih dari sepuluh karakter.')
            ->set('gambar_utama', 'berita/'.$this->token.'-baru.png')
            ->set('status_publikasi', 'published')
            ->call('simpan')
            ->assertHasNoErrors()
            ->assertRedirect(route('admin.berita'));

        $baru = Berita::where('slug', $slugAsli.'-2')->first();

        $this->assertNotNull($baru, 'Slug kembar harus diberi akhiran berurutan, bukan rand() yang bisa tetap bentrok.');
    }

    public function test_ber8_form_edit_atikel_yang_sudah_dihapus_tab_lain(): void
    {
        $berita = $this->buatBerita('Berita Hilang '.$this->token);

        Livewire::test(BeritaForm::class, ['id' => $berita->id])
            ->assertSet('beritaId', $berita->id);

        $berita->forceDelete();

        Livewire::test(BeritaForm::class)
            ->set('beritaId', (string) Str::uuid())
            ->set('judul', 'Berita Hilang '.$this->token)
            ->set('slug', $berita->slug)
            ->set('kategori_id', $this->kategori->id)
            ->set('ringkasan', 'Ringkasan berita uji ronde tujuh dari formulir.')
            ->set('isi_konten', 'Isi konten berita uji ronde tujuh yang panjangnya lebih dari sepuluh karakter.')
            ->set('gambar_utama', 'berita/contoh.png')
            ->call('simpan')
            ->assertRedirect(route('admin.berita'));

        $this->assertStringContainsString('sudah dihapus', $this->pesan());
        $this->assertDatabaseMissing('media_berita', ['slug' => $berita->slug]);
    }

    // =========================================================================
    // BER-6b — gerbang jangkauan penyimpanan
    // =========================================================================

    /**
     * Berkas PNG 1x1 nyata supaya uploadGambar tidak berhenti di validasi MIME lebih
     * dulu; yang mau diuji adalah perilaku terhadap endpoint yang tidak menjawab.
     */
    private function berkasPng(): UploadedFile
    {
        $jalur = tempnam(sys_get_temp_dir(), 'qa7').'.png';
        file_put_contents(
            $jalur,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
        );

        return new UploadedFile($jalur, 'qa7.png', 'image/png', null, true);
    }

    public function test_ber6_panggilan_penyimpanan_dibatasi_ketika_endpoint_tidak_menjawab(): void
    {
        // Fake dari Tests\TestCase ditukar dengan disk s3 "asli" yang endpoint-nya dibuang
        // ke alamat tanpa-rute. Bila gerbang jangkauan lepas, panggilan ini menggantung
        // ~95 detik (terukur) dan seluruh suite ikut mandek.
        config([
            'filesystems.upload' => 'minio',
            'filesystems.disks.minio' => [
                'driver' => 's3',
                'key' => 'qa7-kunci',
                'secret' => 'qa7-rahasia',
                'region' => 'us-east-1',
                'bucket' => 'qa7-bucket',
                'endpoint' => 'https://240.0.0.1:9443',
                'use_path_style_endpoint' => true,
                'connect_timeout' => 3,
                'timeout' => 15,
            ],
        ]);
        Storage::purge('minio');

        $layanan = app(StorageService::class);
        $this->assertSame('minio', $layanan->disk());

        $mulai = microtime(true);
        $hasil = $layanan->hapusFile('berita/'.$this->token.'.png');
        $durasiHapus = microtime(true) - $mulai;

        $this->assertFalse($hasil, 'Penghapusan berkas dilewati saat endpoint tidak menjawab.');
        $this->assertLessThan(15.0, $durasiHapus, 'hapusFile tidak boleh menunggu SDK AWS menyerah.');

        $mulai = microtime(true);
        try {
            $layanan->uploadGambar($this->berkasPng(), 'berita');
            $this->fail('Unggah ke endpoint mati seharusnya ditolak sebelum menulis.');
        } catch (\RuntimeException $e) {
            $this->assertLessThan(15.0, microtime(true) - $mulai);
            $this->assertStringContainsString('tidak dapat dijangkau', $e->getMessage());
        }
    }

    public function test_ber6_hasil_probe_jangkauan_punya_kedaluwarsa(): void
    {
        // Pekerja php-fpm berumur panjang: kalau hasil probe hanya ditahan per nama disk
        // tanpa tenggat, satu gangguan jaringan membuat upload ditolak sampai prosesnya
        // didaur ulang. Kunci cache wajib memuat endpoint dan ada TTL-nya.
        $isi = (string) file_get_contents(base_path('app/Services/StorageService.php'));

        $this->assertStringContainsString('$kunci = $disk . \'|\' . $endpoint', $isi);
        $this->assertMatchesRegularExpression('/\$ttlProbe\s*=\s*\d+(\.\d+)?;/', $isi);
        $this->assertMatchesRegularExpression('/microtime\(true\)\s*-\s*\$hasil\[\$kunci\]\[.pada.\]/', $isi);
    }

    public function test_ber6_konfigurasi_disk_punya_batas_waktu(): void
    {
        // Tests\TestCase menukar disk s3 dengan fake, jadi konfigurasi dibaca dari filenya.
        $konfig = (require base_path('config/filesystems.php'))['disks']['minio'];

        foreach (['connect_timeout' => 5, 'timeout' => 30] as $butir => $maksimal) {
            $this->assertArrayHasKey($butir, $konfig, "Disk minio perlu opsi $butir.");
            $this->assertLessThanOrEqual($maksimal, (float) $konfig[$butir]);
        }

        $this->assertSame('standard', $konfig['retries']['mode']);
        $this->assertLessThanOrEqual(3, $konfig['retries']['max_attempts']);
    }

    // =========================================================================
    // Regresi: alur CRUD yang sudah ada tetap hidup
    // =========================================================================

    public function test_regresi_inlin_edit_dan_status_tetap_bekerja(): void
    {
        $berita = $this->buatBerita('Berita Inline '.$this->token);
        $lain = $this->buatBerita('Berita Pasang '.$this->token);
        $judulBaru = 'Judul ganti '.$lain->judul;

        Livewire::test(BeritaKelola::class)
            ->call('updateFieldInline', $berita->id, 'judul', $judulBaru)
            ->assertHasNoErrors();

        $ini = Berita::find($berita->id);
        $this->assertSame($judulBaru, $ini->judul);
        $this->assertSame(Str::slug($judulBaru), $ini->slug, 'Slug ikut judul yang belum dipakai siapa pun.');

        // Judul ditiru dari artikel lain -> slug wajib bernomor, bukan menabrak UNIQUE.
        Livewire::test(BeritaKelola::class)
            ->call('updateFieldInline', $berita->id, 'judul', $lain->judul)
            ->assertHasNoErrors();
        $this->assertSame(Str::slug($lain->judul).'-2', Berita::find($berita->id)->slug);

        Livewire::test(BeritaKelola::class)->call('toggleUnggulan', $berita->id);
        $this->assertTrue(Berita::find($berita->id)->status_unggulan);

        Livewire::test(BeritaKelola::class)->call('toggleStatus', $berita->id);
        $this->assertSame('draft', Berita::find($berita->id)->status_publikasi);

        Livewire::test(BeritaKelola::class)->call('duplikatBerita', $berita->id);
        $salinan = Berita::where('judul', '[Salinan] '.$lain->judul)->first();
        $this->assertNotNull($salinan);
        $this->assertSame('draft', $salinan->status_publikasi);
        $this->assertNotSame(Berita::find($berita->id)->slug, $salinan->slug);
    }
}
