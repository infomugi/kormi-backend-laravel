<?php

namespace Tests\Feature;

use App\Models\Content\Berita;
use App\Models\Kormi\Event;
use App\Models\Kormi\EventCabang;
use App\Models\Kormi\Inorga;
use App\Models\Kormi\Sapras;
use App\Services\StorageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regresi M-2 (ronde 4): kolom berkas di database hanya menyimpan PATH object bucket, jadi
 * konsumen API publik (mobile app / PWA) tidak bisa langsung memuat gambarnya.
 *
 * Aturan yang dijaga test ini:
 *  1. Kunci JSON yang SUDAH ada tidak boleh dihapus atau diganti tipenya — path mentah tetap
 *     tercetak apa adanya (konsumen lama membaca logo_url / banner_url / foto_url / dst).
 *  2. Di sebelahnya muncul kunci baru berakhiran `_tautan` berisi URL yang bisa dimuat,
 *     bertanda tangan 60 MENIT lewat argumen eksplisit (default StorageService 720 menit
 *     sengaja tidak diubah).
 *  3. URL eksternal diteruskan apa adanya, kolom kosong menjadi null, dan path yang objectnya
 *     sudah hilang menjadi null — BUKAN URL yang pasti berujung 404.
 *
 * Transformasinya ada di lapisan rute (routes/api.php), bukan lewat `protected $appends`
 * accessor model, sehingga kolom yang nama accessor-nya sama dengan nama kolom (Sapras) tidak
 * tertimpa. Test tidak menyentuh bucket asli: StorageService ditukar dengan stub deterministik
 * supaya assertion tidak pernah hijau hanya karena accessor mengembalikan null di bawah fake.
 * Semua perubahan baris DB dibatalkan DatabaseTransactions.
 */
class ApiTautanBerkasTest extends TestCase
{
    use DatabaseTransactions;

    /** @var StorageService&object{objekAda: array, panggilan: array} */
    private $layanan;

    protected function setUp(): void
    {
        parent::setUp();

        $stub = new class extends StorageService {
            /** path bucket yang dianggap ADA sebagai object S3 */
            public array $objekAda = [];

            /** rekaman pemanggilan: ['exists' => [path, ...], 'url' => [[path, menit], ...]] */
            public array $panggilan = ['exists' => [], 'url' => []];

            public function exists(?string $path): bool
            {
                $this->panggilan['exists'][] = $path;

                return in_array((string) $path, $this->objekAda, true);
            }

            public function getTemporaryUrl(?string $path, int $menitExpiry = 720, array $opsiGet = []): ?string
            {
                $this->panggilan['url'][] = [$path, $menitExpiry];

                if ($path === null || $path === '') {
                    return null;
                }

                if (preg_match('#^https?://#i', $path)) {
                    return $path;
                }

                return 'https://bucket-stub.test/' . ltrim($path, '/') . '?X-Amz-Expires=' . ($menitExpiry * 60);
            }
        };

        $this->app->instance(StorageService::class, $stub);
        $this->layanan = $stub;
    }

    /** Kunci baru harus memakai 60 menit, bukan default layanan. */
    private function assertTautanEnamPuluhMenit(?string $tautan, string $path, string $konteks): void
    {
        $this->assertSame(
            'https://bucket-stub.test/' . $path . '?X-Amz-Expires=3600',
            $tautan,
            $konteks . ': kunci _tautan wajib berupa URL bucket bertanda tangan 60 menit'
        );

        $pemakaian = array_values(array_filter(
            $this->layanan->panggilan['url'],
            static fn (array $panggilan): bool => $panggilan[0] === $path
        ));

        $this->assertNotEmpty($pemakaian, $konteks . ': path tidak pernah ditandatangani');

        // B-3 (Ronde 6): pada /v1/sapras accessor foto_full_url ditandatangani lebih dulu
        // (default 720 menit) sebelum kunci _tautan dibuat, jadi urutan pemanggilan tidak
        // lagi selalu 60 menit di indeks pertama. Yang diuji: harus ADA pemanggilan dengan
        // umur 60 menit eksplisit untuk path yang sama — itulah yang menghasilkan tautan.
        $umur = array_column($pemakaian, 1);

        $this->assertContains(
            60,
            $umur,
            $konteks . ': umur tanda tangan harus dikirim eksplisit 60 menit (tercatat: ' . implode(', ', $umur) . ')'
        );
    }

    public function test_pengaturan_mempertahankan_path_mentah_dan_menambah_tautan(): void
    {
        DB::table('sys_pengaturan_situs')->where('kunci_pengaturan', 'logo_path')
            ->update(['nilai_pengaturan' => 'pengaturan/qa-m2-ada.png']);
        DB::table('sys_pengaturan_situs')->where('kunci_pengaturan', 'favicon_path')
            ->update(['nilai_pengaturan' => 'pengaturan/qa-m2-hilang.png']);

        $this->layanan->objekAda = ['pengaturan/qa-m2-ada.png'];

        $data = $this->getJson('/api/v1/pengaturan')
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('data.logo_path', 'pengaturan/qa-m2-ada.png')
            ->assertJsonPath('data.favicon_path', 'pengaturan/qa-m2-hilang.png')
            ->json('data');

        $this->assertArrayHasKey('logo_tautan', $data, 'kunci logo_tautan belum ditambahkan');
        $this->assertTautanEnamPuluhMenit(
            $data['logo_tautan'],
            'pengaturan/qa-m2-ada.png',
            '/v1/pengaturan logo'
        );

        $this->assertArrayHasKey('favicon_tautan', $data, 'kunci favicon_tautan belum ditambahkan');
        $this->assertNull($data['favicon_tautan'], 'object hilang wajib menjadi null, bukan URL 404');
    }

    /**
     * Baris berita penanda qa. Dibuat lewat DB::table (kolom eksplisit) supaya tidak bergantung
     * pada $fillable, dan hilang sendiri saat DatabaseTransactions melakukan rollback.
     */
    private function beritaQa(string $slug, string $gambarUtama): string
    {
        DB::table('media_berita')->where('slug', $slug)->delete();

        $acuan = DB::table('media_berita')->orderBy('id')->first();
        $this->assertNotNull($acuan, 'media_berita kosong total; butuh satu baris acuan untuk FK kategori_id/penulis_id');

        $id = (string) Str::uuid();

        DB::table('media_berita')->insert([
            'id' => $id,
            'kategori_id' => $acuan->kategori_id,
            'penulis_id' => $acuan->penulis_id,
            'judul' => 'QA M-2 ' . $slug,
            'slug' => $slug,
            'ringkasan' => 'Baris penanda qa untuk uji kunci _tautan di routes/api.php.',
            'isi_konten' => '<p>Penanda qa. <img src="/berkas/berita/konten/qa-m2.png"></p>',
            'gambar_utama' => $gambarUtama,
            'status_publikasi' => 'published',
            'tanggal_publikasi' => now()->subMinute(),
            'dibuat_pada' => now(),
            'diperbarui_pada' => now(),
        ]);

        return $id;
    }

    public function test_berita_list_mempertahankan_gambar_utama_dan_menambah_gambar_utama_tautan(): void
    {
        // Tiga varian dibuat sebagai baris qa tersendiri supaya test tidak bergantung pada
        // data demo yang sedang dipakai anggota tim lain (media_berita hanya punya 2 baris
        // published yang tidak dihapus secara login).
        $ada = $this->beritaQa('qa-m2-list-ada', 'berita/qa-m2-ada.jpg');
        $kosong = $this->beritaQa('qa-m2-list-kosong', '');
        $luar = $this->beritaQa('qa-m2-list-luar', 'https://images.unsplash.com/qa-m2-luar.jpg');

        $this->layanan->objekAda = ['berita/qa-m2-ada.jpg'];

        $respon = $this->getJson('/api/v1/berita?per_page=50')->assertOk()->assertJsonPath('sukses', true);
        $baris = collect($respon->json('data.data'))->keyBy('id');

        foreach (['ada' => $ada, 'kosong' => $kosong, 'luar' => $luar] as $label => $dipilih) {
            $this->assertTrue($baris->has($dipilih), "baris qa '$label' tidak muncul di /v1/berita");
            $this->assertArrayHasKey('gambar_utama_tautan', $baris[$dipilih], "kunci gambar_utama_tautan belum ditambahkan ($label)");
        }

        $this->assertSame('berita/qa-m2-ada.jpg', $baris[$ada]['gambar_utama'], 'path mentah tidak boleh tertimpa');
        $this->assertTautanEnamPuluhMenit($baris[$ada]['gambar_utama_tautan'], 'berita/qa-m2-ada.jpg', '/v1/berita list');

        $this->assertSame('', $baris[$kosong]['gambar_utama'], 'kolom kosong tidak boleh berubah isi');
        $this->assertNull($baris[$kosong]['gambar_utama_tautan'], 'kolom kosong wajib menjadi null');

        $this->assertSame(
            'https://images.unsplash.com/qa-m2-luar.jpg',
            $baris[$luar]['gambar_utama_tautan'],
            'URL eksternal harus diteruskan apa adanya'
        );
        $this->assertSame(
            'https://images.unsplash.com/qa-m2-luar.jpg',
            $baris[$luar]['gambar_utama'],
            'URL eksternal pada kunci lama tidak boleh disentuh'
        );

        // Absolutisasi isi_konten (perilaku lama) tidak boleh ikut berubah.
        $this->assertStringContainsString(
            rtrim((string) config('app.url'), '/') . '/berkas/berita/konten/qa-m2.png',
            $baris[$ada]['isi_konten']
        );
    }

    public function test_berita_detail_menambah_gambar_utama_tautan(): void
    {
        $this->beritaQa('qa-m2-detail', 'berita/qa-m2-detail.jpg');
        $this->layanan->objekAda = ['berita/qa-m2-detail.jpg'];

        $data = $this->getJson('/api/v1/berita/qa-m2-detail')->assertOk()->json('data');

        $this->assertSame('berita/qa-m2-detail.jpg', $data['gambar_utama']);
        $this->assertTautanEnamPuluhMenit($data['gambar_utama_tautan'], 'berita/qa-m2-detail.jpg', '/v1/berita/{slug}');

        // Objek hilang pada endpoint detail pun tetap HTTP 200 dengan null, bukan 404.
        DB::table('media_berita')->where('slug', 'qa-m2-detail')
            ->update(['gambar_utama' => 'berita/qa-m2-hilang.jpg']);
        $this->layanan->objekAda = [];

        $detail = $this->getJson('/api/v1/berita/qa-m2-detail')->assertOk()->json('data');
        $this->assertSame('berita/qa-m2-hilang.jpg', $detail['gambar_utama']);
        $this->assertNull($detail['gambar_utama_tautan'], 'objek hilang wajib null, bukan URL 404');
    }

    public function test_inorga_menambah_logo_tautan_tanpa_mengubah_logo_url(): void
    {
        $ada = DB::table('kormi_inorga')->orderBy('id')->value('id');
        $kosong = DB::table('kormi_inorga')->where('id', '!=', $ada)->orderBy('id')->value('id');

        $this->assertNotNull($ada, 'kormi_inorga kosong: test tidak bisa membuktikan transformasi');

        DB::table('kormi_inorga')->where('id', $ada)->update(['logo_url' => 'inorga/qa-m2-ada.png']);
        DB::table('kormi_inorga')->where('id', $kosong)->update(['logo_url' => '']);
        $this->layanan->objekAda = ['inorga/qa-m2-ada.png'];

        $baris = collect($this->getJson('/api/v1/inorga')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('inorga/qa-m2-ada.png', $baris[$ada]['logo_url'], 'logo_url tidak boleh di-retype');
        $this->assertTautanEnamPuluhMenit($baris[$ada]['logo_tautan'], 'inorga/qa-m2-ada.png', '/v1/inorga');

        $this->assertSame('', $baris[$kosong]['logo_url'], 'kolom kosong tidak boleh berubah jadi null');
        $this->assertNull($baris[$kosong]['logo_tautan']);

        // Satu path hanya di-HEAD sekali walau dipakai ber-baris (memo per permintaan).
        $this->assertSame(
            count(array_unique(array_filter($this->layanan->panggilan['exists']))),
            count(array_filter($this->layanan->panggilan['exists'])),
            'exists() dipanggil berulang untuk path yang sama'
        );
    }

    public function test_event_menambah_tautan_banner_logo_juknis_dan_inorga(): void
    {
        $eventId = DB::table('event_kegiatan')->where('status_publikasi', true)->orderBy('id')->value('id');
        $this->assertNotNull($eventId, 'event_kegiatan kosong: test tidak bisa membuktikan transformasi');

        DB::table('event_kegiatan')->where('id', $eventId)->update([
            'banner_url' => 'event/qa-m2-banner.jpg',
            'logo_event_url' => 'event/qa-m2-logo-hilang.png',
        ]);

        $cabang = DB::table('event_cabang')->where('event_id', $eventId)->orderBy('id')->value('id');
        $inorgaId = DB::table('kormi_inorga')->orderBy('id')->value('id');

        DB::table('event_cabang')->where('id', $cabang)->update([
            'aturan_juknis_url' => 'event/qa-m2-juknis.pdf',
            'inorga_id' => $inorgaId,
        ]);
        DB::table('kormi_inorga')->where('id', $inorgaId)->update(['logo_url' => 'inorga/qa-m2-cabang.png']);

        $this->layanan->objekAda = [
            'event/qa-m2-banner.jpg',
            'event/qa-m2-juknis.pdf',
            'inorga/qa-m2-cabang.png',
        ];

        $data = $this->getJson('/api/v1/event')->assertOk()->assertJsonPath('sukses', true)->json('data');
        $event = collect($data)->firstWhere('id', $eventId);

        $this->assertNotNull($event, 'event tidak ada di /v1/event');
        $this->assertSame('event/qa-m2-banner.jpg', $event['banner_url'], 'banner_url tidak boleh di-retype');
        $this->assertTautanEnamPuluhMenit($event['banner_tautan'], 'event/qa-m2-banner.jpg', '/v1/event banner');

        $this->assertSame('event/qa-m2-logo-hilang.png', $event['logo_event_url']);
        $this->assertArrayHasKey('logo_event_tautan', $event);
        $this->assertNull($event['logo_event_tautan'], 'object hilang wajib null, bukan URL 404');

        $juknis = collect($event['cabang'])->firstWhere('id', $cabang);
        $this->assertNotNull($juknis, 'cabang tidak ikut di-serialize');
        $this->assertSame('event/qa-m2-juknis.pdf', $juknis['aturan_juknis_url']);
        $this->assertTautanEnamPuluhMenit($juknis['juknis_tautan'], 'event/qa-m2-juknis.pdf', '/v1/event juknis');

        $this->assertTautanEnamPuluhMenit(
            $juknis['inorga']['logo_tautan'],
            'inorga/qa-m2-cabang.png',
            '/v1/event cabang.inorga'
        );

        // Relasi jadwal tidak punya kolom berkas, jadi tidak ditransformasi.
        $this->assertArrayNotHasKey('jadwal_tautan', $event);
        foreach ($event['jadwal'] ?? [] as $jadwal) {
            $this->assertArrayNotHasKey('tautan', $jadwal);
        }
    }

    public function test_klasemen_tetap_200_karena_tanpa_kolom_berkas(): void
    {
        $eventId = DB::table('event_kegiatan')->orderBy('id')->value('id');
        $this->assertNotNull($eventId, 'event_kegiatan kosong');

        $this->getJson('/api/v1/event/' . $eventId . '/klasemen')->assertOk()->assertJsonPath('sukses', true);
    }

    public function test_sapras_membaca_path_asli_lewat_kunci_baru(): void
    {
        $id = DB::table('sarpras_fasilitas')->orderBy('id')->value('id');
        $hilang = DB::table('sarpras_fasilitas')->where('id', '!=', $id)->orderBy('id')->value('id');

        $this->assertNotNull($id, 'sarpras_fasilitas kosong: test tidak bisa membuktikan transformasi');

        DB::table('sarpras_fasilitas')->where('id', $id)->update(['foto_url' => 'sapras/qa-m2-ada.jpg']);
        DB::table('sarpras_fasilitas')->where('id', $hilang)->update(['foto_url' => 'sapras/qa-m2-hilang.jpg']);
        $this->layanan->objekAda = ['sapras/qa-m2-ada.jpg'];

        $baris = collect($this->getJson('/api/v1/sapras')->assertOk()->json('data'))->keyBy('id');

        $this->assertTautanEnamPuluhMenit($baris[$id]['foto_tautan'], 'sapras/qa-m2-ada.jpg', '/v1/sapras');

        // B-3 (Ronde 6): accessor Sapras berganti nama menjadi foto_full_url, jadi kunci
        // foto_url tidak lagi dihasilkan Eloquent sendiri. routes/api.php menulis kedua kunci
        // itu lewat setAttribute() dari hasil accessor, dan foto_tautan tetap dari
        // getRawOriginal() (path mentah) — bentuk respons tidak berubah, hanya sumber nilainya.
        $this->assertSame(
            'https://bucket-stub.test/sapras/qa-m2-ada.jpg?X-Amz-Expires=43200',
            $baris[$id]['foto_url'],
            'kunci lama foto_url tetap hasil accessor (default 720 menit), tidak boleh tertimpa'
        );
        $this->assertSame(
            'https://bucket-stub.test/sapras/qa-m2-hilang.jpg?X-Amz-Expires=43200',
            $baris[$hilang]['foto_url'],
            'kunci lama foto_url tetap hasil accessor untuk object hilang'
        );
        $this->assertNull($baris[$hilang]['foto_tautan'], 'object hilang wajib null, bukan URL 404');
    }

    public function test_transformasi_bukan_lewat_appends_dan_throttle_tetap(): void
    {
        foreach ([Berita::class, Inorga::class, Event::class, EventCabang::class, Sapras::class] as $model) {
            $this->assertEmpty(
                (new $model)->getAppends(),
                $model . ': transformasi M-2 tidak boleh lewat protected $appends'
            );
        }

        $rute = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === 'api/v1/event');

        $this->assertNotNull($rute, 'rute api/v1/event hilang');
        $this->assertContains('throttle:60,1', $rute->gatherMiddleware(), 'rate limit publik harus tetap 60/menit');
    }

    public function test_umur_default_layanan_tidak_diubah(): void
    {
        $param = (new \ReflectionMethod(StorageService::class, 'getTemporaryUrl'))->getParameters();

        $this->assertSame(
            720,
            $param[1]->getDefaultValue(),
            'default umur tanda tangan StorageService sengaja tidak diubah'
        );
    }
}
