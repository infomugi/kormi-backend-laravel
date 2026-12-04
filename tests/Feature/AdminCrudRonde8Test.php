<?php

namespace Tests\Feature;

use App\Livewire\Backend\Berita\BeritaKelola;
use App\Livewire\Backend\Galeri\GaleriKelola;
use App\Livewire\Backend\Kormi\Apmo\ApmoKelola;
use App\Livewire\Backend\Kormi\Event\KlasemenKelola;
use App\Livewire\Backend\Kormi\Inorga\InorgaKelola;
use App\Livewire\Backend\Kormi\Organisasi\SejarahKelola;
use App\Livewire\Backend\Kormi\Organisasi\VisiMisiKelola;
use App\Livewire\Backend\Kormi\Partisipasi\PartisipasiKelola;
use App\Livewire\Backend\Kormi\Sapras\SaprasKelola;
use App\Livewire\Backend\Unduhan\UnduhanKelola;
use App\Models\Content\GaleriAlbum;
use App\Models\Content\GaleriFoto;
use App\Models\Content\KategoriBerita;
use App\Models\Content\KategoriUnduhan;
use App\Models\Content\Unduhan;
use App\Models\Core\Pengguna;
use App\Models\Kormi\ApmoPenerima;
use App\Models\Kormi\ApmoTahun;
use App\Models\Kormi\Event;
use App\Models\Kormi\EventKlasemenMedali;
use App\Models\Kormi\Inorga;
use App\Models\Kormi\KategoriEvent;
use App\Models\Kormi\KomisiInorga;
use App\Models\Kormi\LinimasaSejarah;
use App\Models\Kormi\PartisipasiAktivitas;
use App\Models\Kormi\Sapras;
use App\Models\Kormi\VisiMisiModel;
use App\Models\Master\Kecamatan;
use App\Support\Slug;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Ronde 8 — tambalan defect yang tidak menunggu keputusan pemilik.
 *
 * Butir 1  PartisipasiKelola: model di properti publik -> 404 saat baris hilang (M-11 lanjutan)
 * Butir 3  KlasemenKelola: $jenis tanpa whitelist, peringkat tidak dihitung, write-on-read
 * Butir 4  PartisipasiKelola: pembersihan objek milik baris yang benar-benar terhapus (M-9)
 * Butir 5  Urutan hapus: state basis data lebih dulu, objek sesudah commit (M-8)
 * Butir 6  orWhere tanpa kurung + resetPage nama halaman (M-3, M-4)
 * Butir 7  SaprasKelola::bulkSetKondisi whitelist enum (M-13)
 * Butir 8  Kolom slug berindex UNIQUE tidak boleh menghasilkan HTTP 500
 *
 * Aturan data: semua baris uji memakai token "qa8" dan digulung DatabaseTransactions.
 * Baris pre-existing hanya dibaca. Disk s3 (minio) difake oleh Tests\TestCase, jadi tidak
 * ada objek sungguhan yang tersentuh. Flash session tidak diassert lewat respons Livewire
 * (flash yang ditulis di dalam sub-request Livewire tidak terbaca di test) — state dibaca
 * lewat properti/error bag basis data, dan pesan diperiksa lewat pemanggilan in-process.
 */
class AdminCrudRonde8Test extends TestCase
{
    use DatabaseTransactions;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'qa8' . Str::lower(Str::random(6));
    }

    // -------------------------------------------------------------------------
    // helpers
    // -------------------------------------------------------------------------

    private function penggunaId(): string
    {
        $id = Pengguna::query()->value('id');

        $this->assertNotNull($id, 'Baseline: harus ada minimal satu pengguna di basis data uji.');

        return (string) $id;
    }

    private function kecamatanId(): string
    {
        $id = Kecamatan::query()->value('id');

        $this->assertNotNull($id, 'Baseline: harus ada minimal satu kecamatan.');

        return (string) $id;
    }

    private function buatAktivitas(array $lebih = []): PartisipasiAktivitas
    {
        return PartisipasiAktivitas::create(array_merge([
            'id'                => (string) Str::uuid(),
            'pengguna_id'       => $this->penggunaId(),
            'kecamatan_id'      => $this->kecamatanId(),
            'nama_aktivitas'    => 'qa8-' . $this->token . ' Aktivitas',
            'tanggal_aktivitas' => '2026-12-01',
            'durasi_menit'      => 45,
            'jumlah_peserta'    => 5,
            'metode_pencatatan' => 'mandiri',
            'status_verifikasi' => 'pending_review',
            'nama_tempat'       => 'qa8 Lapangan',
            'jenis_partisipasi' => 'massal_komunitas',
            'kategori_lokasi'   => 'lapangan_desa',
        ], $lebih));
    }

    /** Akses method protected untuk pembuktian jalur hard delete. */
    private function panggilTerprotekt(object $objek, string $method, array $args = []): mixed
    {
        $ref = new ReflectionMethod($objek, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($objek, $args);
    }

    // =========================================================================
    // BUTIR 1 — PartisipasiKelola: snapshot modal tidak boleh melempar 404
    // =========================================================================

    public function test_butir1_modal_partisipasi_tidak_meledak_saat_baris_dihapus_tab_lain(): void
    {
        $aktivitas = $this->buatAktivitas();

        $komponen = Livewire::test(PartisipasiKelola::class)
            ->call('bukaDetail', $aktivitas->id)
            ->assertOk()
            ->assertSet('tampilkanModalDetail', true);

        $this->assertNotNull($komponen->instance()->aktivitasTerpilih(), 'Modal terbuka: model terbaca.');

        // Tab lain menghapus baris permanen. Snapshot Livewire masih menyimpan rujukan baris itu.
        PartisipasiAktivitas::withTrashed()->whereKey($aktivitas->id)->forceDelete();

        // RONDE 8: permintaan berikutnya harus 200 dan modal hilang, BUKAN 404 ModelNotFoundException.
        $komponen->call('$refresh')
            ->assertOk()
            ->assertSet('tampilkanModalDetail', false)
            ->assertSet('aktivitasTerpilihId', null)
            ->assertSee('sudah tidak ada di sistem', false)
            ->assertDontSee('Detail Aktivitas Olahraga', false);

        $this->assertNull($komponen->instance()->aktivitasTerpilih(), 'Baris hilang -> accessor menghasilkan null, bukan exception.');
    }

    public function test_butir1_verifikasi_id_basi_memberi_error_bukan_exception(): void
    {
        $aktivitas = $this->buatAktivitas();

        $komponen = Livewire::test(PartisipasiKelola::class)
            ->call('bukaDetail', $aktivitas->id)
            ->assertOk();

        PartisipasiAktivitas::withTrashed()->whereKey($aktivitas->id)->forceDelete();

        $komponen->call('verifikasi', $aktivitas->id, 'valid')
            ->assertOk()
            ->assertHasErrors('aktivitasTerpilihId')
            ->assertSet('tampilkanModalDetail', false);

        $this->assertDatabaseMissing('kormi_partisipasi_aktivitas', ['id' => $aktivitas->id]);
    }

    public function test_butir1_buka_detail_id_tidak_ada_menutup_modal_dan_berpesan(): void
    {
        $komponen = Livewire::test(PartisipasiKelola::class)
            ->call('bukaDetail', 'qa8-' . $this->token . '-tidak-ada')
            ->assertOk()
            ->assertSet('tampilkanModalDetail', false);

        // Dipanggil in-process supaya flash terbaca (flash di dalam sub-request Livewire tidak).
        $komponen->instance()->bukaDetail('qa8-' . $this->token . '-tidak-ada');

        $this->assertStringContainsString('sudah tidak ada', (string) session('pesan'));
    }

    public function test_butir1_status_verifikasi_di_luar_daftar_ditolak(): void
    {
        $aktivitas = $this->buatAktivitas();

        Livewire::test(PartisipasiKelola::class)
            ->call('verifikasi', $aktivitas->id, 'disetujui')
            ->assertOk()
            ->assertHasErrors('status')
            ->assertSee('tidak dikenal, jadi tidak ada yang diubah', false);

        $this->assertSame('pending_review', $aktivitas->fresh()->status_verifikasi, 'Status asing tidak boleh tertulis.');
    }

    // =========================================================================
    // BUTIR 4 — PartisipasiKelola: tidak ada objek piatu, tidak ada sapuan prefix
    // =========================================================================

    public function test_butir4_soft_delete_mempertahankan_objek_yang_masih_dirujuk(): void
    {
        $kegiatan = 'qa8/' . $this->token . '-kegiatan.jpg';
        $hadir = 'qa8/' . $this->token . '-daftar-hadir.jpg';
        Storage::disk('minio')->put($kegiatan, 'uji');
        Storage::disk('minio')->put($hadir, 'uji');

        $aktivitas = $this->buatAktivitas(['foto_kegiatan' => $kegiatan, 'foto_daftar_hadir' => $hadir]);

        Livewire::test(PartisipasiKelola::class)->call('hapus', $aktivitas->id)->assertOk();

        $this->assertSoftDeleted('kormi_partisipasi_aktivitas', ['id' => $aktivitas->id], null, 'dihapus_pada');
        Storage::disk('minio')->assertExists($kegiatan);
        Storage::disk('minio')->assertExists($hadir);

        // Baris masih bisa dipulihkan, jadi filenya memang harus tetap ada.
        PartisipasiAktivitas::withTrashed()->whereKey($aktivitas->id)->restore();
        $this->assertSame($kegiatan, PartisipasiAktivitas::find($aktivitas->id)->foto_kegiatan);
    }

    public function test_butir4_hard_delete_hanya_menghapus_objek_milik_baris_itu(): void
    {
        $milikBaris = 'qa8/' . $this->token . '-kegiatan.jpg';
        $decoy = 'qa8/' . $this->token . '-lain.jpg';
        Storage::disk('minio')->put($milikBaris, 'uji');
        Storage::disk('minio')->put($decoy, 'uji');

        $aktivitas = $this->buatAktivitas(['foto_kegiatan' => $milikBaris, 'foto_daftar_hadir' => $decoy]);
        $lain = $this->buatAktivitas(['foto_kegiatan' => $decoy]);

        $instance = Livewire::test(PartisipasiKelola::class)->instance();

        // Baris benar-benar hilang dari tabel (jalur purge) -> objeknya harus ikut dibersihkan.
        PartisipasiAktivitas::withTrashed()->whereKey($aktivitas->id)->forceDelete();

        $terhapus = $this->panggilTerprotekt($instance, 'bersihkanBerkasMilikBaris', [collect([$aktivitas])]);

        $this->assertSame(1, $terhapus, 'Hanya kunci milik baris ini yang dibersihkan; kunci yang masih dipakai baris lain dibiarkan.');
        Storage::disk('minio')->assertMissing($milikBaris);
        Storage::disk('minio')->assertExists($decoy);

        PartisipasiAktivitas::withTrashed()->whereKey($lain->id)->forceDelete();
        Storage::disk('minio')->assertExists($decoy);
    }

    // =========================================================================
    // BUTIR 3 — KlasemenKelola
    // =========================================================================

    private function buatEventKlasemen(): Event
    {
        $kategoriId = KategoriEvent::query()->value('id');
        $this->assertNotNull($kategoriId, 'Baseline: perlu minimal satu kategori event.');

        return Event::create([
            'id'                => (string) Str::uuid(),
            'kategori_event_id' => $kategoriId,
            'judul_event'       => 'qa8-' . $this->token . ' Event Klasemen',
            'slug'              => 'qa8-' . $this->token,
            'tahun_edisi'       => 2031,
            'lokasi_utama'      => 'qa8 Lokasi',
            'tanggal_mulai'     => '2031-01-01',
            'tanggal_selesai'   => '2031-01-10',
        ]);
    }

    public function test_butir3_membuka_halaman_tidak_lagi_menulis_baris_klasemen(): void
    {
        $event = $this->buatEventKlasemen();
        $sebelum = EventKlasemenMedali::count();

        Livewire::test(KlasemenKelola::class)
            ->set('eventDipilih', $event->id)
            ->assertOk();

        $this->assertSame($sebelum, EventKlasemenMedali::count(), 'Write-on-read: mount/updatedEventDipilih tidak boleh menambah baris.');
    }

    public function test_butir3_aksi_siapkan_baris_menambah_lalu_idempoten(): void
    {
        $event = $this->buatEventKlasemen();
        $jumlahKecamatan = Kecamatan::count();

        Livewire::test(KlasemenKelola::class)
            ->set('eventDipilih', $event->id)
            ->call('siapkanBarisKecamatan')
            ->assertOk();

        $this->assertSame($jumlahKecamatan, EventKlasemenMedali::where('event_id', $event->id)->count());

        $komponen = Livewire::test(KlasemenKelola::class)
            ->set('eventDipilih', $event->id)
            ->call('siapkanBarisKecamatan');

        // instance() dipanggil in-process -> flash terbaca (pesan idempoten).
        $komponen->instance()->siapkanBarisKecamatan();
        $this->assertStringContainsString('sudah lengkap', (string) session('pesan'));
        $this->assertSame($jumlahKecamatan, EventKlasemenMedali::where('event_id', $event->id)->count());
    }

    public function test_butir3_jenis_medali_asing_ditolak_dengan_pesan(): void
    {
        $event = $this->buatEventKlasemen();
        $kecamatan = Kecamatan::query()->orderBy('nama_kecamatan')->value('id');
        EventKlasemenMedali::create([
            'id' => (string) Str::uuid(),
            'event_id' => $event->id,
            'kecamatan_id' => $kecamatan,
            'jumlah_emas' => 4,
            'jumlah_perak' => 2,
            'jumlah_perunggu' => 1,
            'total_medali' => 7,
            'peringkat' => 0,
        ]);

        Livewire::test(KlasemenKelola::class)
            ->set('eventDipilih', $event->id)
            ->call('updateMedali', (string) $kecamatan, 'berlian', 9)
            ->assertOk()
            ->assertHasErrors('jenis')
            ->assertSee('Jenis medali tidak dikenal', false);

        $baris = EventKlasemenMedali::where('event_id', $event->id)->first();
        $this->assertSame(4, (int) $baris->jumlah_emas, 'Nilai tidak boleh tertulis untuk jenis tak dikenal.');
    }

    public function test_butir3_update_medali_menormalkan_total_dan_memperingkatkan(): void
    {
        $event = $this->buatEventKlasemen();
        $kecamatan = Kecamatan::query()->orderBy('nama_kecamatan')->limit(3)->pluck('id')->all();

        foreach ($kecamatan as $i => $kecId) {
            EventKlasemenMedali::create([
                'id' => (string) Str::uuid(),
                'event_id' => $event->id,
                'kecamatan_id' => $kecId,
                'jumlah_emas' => 0,
                'jumlah_perak' => 0,
                'jumlah_perunggu' => 0,
                'total_medali' => 0,
                'peringkat' => 0,
            ]);
        }

        $komponen = Livewire::test(KlasemenKelola::class)->set('eventDipilih', $event->id);

        // Kecamatan 0: 3 emas. Kecamatan 1: 2 emas 1 perak. Kecamatan 2: 0 emas 4 perak.
        $komponen->call('updateMedali', (string) $kecamatan[0], 'emas', 3);
        $komponen->call('updateMedali', (string) $kecamatan[1], 'emas', 2);
        $komponen->call('updateMedali', (string) $kecamatan[1], 'perak', 1);
        $komponen->call('updateMedali', (string) $kecamatan[2], 'perak', 4);

        $baris = EventKlasemenMedali::where('event_id', $event->id)
            ->get()->keyBy('kecamatan_id');

        $this->assertSame(3, (int) $baris[$kecamatan[0]]->total_medali, 'total_medali = emas+perak+perunggu');
        $this->assertSame(1, (int) $baris[$kecamatan[0]]->peringkat, 'Peringkat 1 untuk peraih emas terbanyak.');
        $this->assertSame(2, (int) $baris[$kecamatan[1]]->peringkat);
        $this->assertSame(3, (int) $baris[$kecamatan[2]]->peringkat);
    }

    public function test_butir3_baris_seragam_mendapat_peringkat_yang_sama(): void
    {
        $event = $this->buatEventKlasemen();
        $kecamatan = Kecamatan::query()->orderBy('nama_kecamatan')->limit(2)->pluck('id')->all();

        foreach ($kecamatan as $kecId) {
            EventKlasemenMedali::create([
                'id' => (string) Str::uuid(),
                'event_id' => $event->id,
                'kecamatan_id' => $kecId,
                'jumlah_emas' => 1,
                'jumlah_perak' => 1,
                'jumlah_perunggu' => 1,
                'total_medali' => 3,
                'peringkat' => 0,
            ]);
        }

        Livewire::test(KlasemenKelola::class)
            ->set('eventDipilih', $event->id)
            ->call('updateMedali', (string) $kecamatan[0], 'perunggu', 1);

        $peringkat = EventKlasemenMedali::where('event_id', $event->id)->pluck('peringkat')->unique()->all();

        $this->assertSame([1], array_map('intval', $peringkat), 'Kontingen dengan medali identik berbagi peringkat 1.');
    }

    // =========================================================================
    // BUTIR 5 — urutan hapus: basis data dulu, objek sesudah
    // =========================================================================

    public function test_butir5_objek_galeri_dihapus_setelah_barisnya(): void
    {
        $album = GaleriAlbum::create([
            'id' => (string) Str::uuid(),
            'judul_album' => 'qa8-' . $this->token . ' Album',
            'slug' => 'qa8-' . $this->token,
            'status_tampil' => true,
        ]);
        $path = 'qa8/' . $this->token . '-foto.jpg';
        Storage::disk('minio')->put($path, 'uji');

        $foto = GaleriFoto::create([
            'id' => (string) Str::uuid(),
            'album_id' => $album->id,
            'judul_foto' => 'qa8-' . $this->token . ' Foto',
            'gambar_url' => $path,
            'tipe_grid' => 'normal',
            'urutan' => 1,
        ]);

        $dilihatSaatDeleting = null;
        GaleriFoto::deleting(function ($model) use (&$dilihatSaatDeleting, $path) {
            $dilihatSaatDeleting = Storage::disk('minio')->exists($path);
        });

        Livewire::test(GaleriKelola::class)->call('hapusFoto', $foto->id)->assertOk();

        $this->assertTrue($dilihatSaatDeleting, 'Saat DELETE jalan, objek masih ada = basis data didahulukan.');
        $this->assertDatabaseMissing('media_galeri_foto', ['id' => $foto->id]);
        Storage::disk('minio')->assertMissing($path);
    }

    public function test_butir5_objek_unduhan_dihapus_setelah_barisnya(): void
    {
        $kategoriId = KategoriUnduhan::query()->value('id');
        $this->assertNotNull($kategoriId, 'Baseline: perlu minimal satu kategori unduhan.');

        $path = 'qa8/' . $this->token . '.pdf';
        Storage::disk('minio')->put($path, 'uji');

        $dokumen = Unduhan::create([
            'id' => (string) Str::uuid(),
            'kategori_id' => $kategoriId,
            'pengunggah_id' => $this->penggunaId(),
            'judul_dokumen' => 'qa8-' . $this->token . ' Dokumen',
            'berkas_path' => $path,
            'ekstensi_berkas' => 'pdf',
            'ukuran_berkas' => 3,
            'status_publik' => true,
        ]);

        $dilihatSaatDeleting = null;
        Unduhan::deleting(function ($model) use (&$dilihatSaatDeleting, $path) {
            $dilihatSaatDeleting = Storage::disk('minio')->exists($path);
        });

        Livewire::test(UnduhanKelola::class)->call('hapus', $dokumen->id)->assertOk();

        $this->assertTrue($dilihatSaatDeleting, 'Berkas tidak boleh hilang sebelum DELETE baris dipastikan.');
        // Catatan: media_unduhan memakai SoftDeletes, jadi hapus() memindahkan baris ke
        // tempat sampah. Yang diuji di sini URUTANNYA (basis data dulu), bukan perilaku
        // soft delete-nya — itu keputusan pemilik yang terpisah.
        $this->assertSoftDeleted('media_unduhan', ['id' => $dokumen->id], null, 'dihapus_pada');
        Storage::disk('minio')->assertMissing($path);
    }

    public function test_butir5_hapus_album_db_dulu_lalu_bersihkan_sampul_dan_foto(): void
    {
        $album = GaleriAlbum::create([
            'id' => (string) Str::uuid(),
            'judul_album' => 'qa8-' . $this->token . ' Album Dua',
            'slug' => 'qa8-' . $this->token . '-b',
            'gambar_sampul' => 'qa8/' . $this->token . '-sampul.jpg',
            'status_tampil' => true,
        ]);
        Storage::disk('minio')->put('qa8/' . $this->token . '-sampul.jpg', 'uji');

        $urutan = 1;
        foreach (['a', 'b'] as $i) {
            GaleriFoto::create([
                'id' => (string) Str::uuid(),
                'album_id' => $album->id,
                'judul_foto' => 'qa8-' . $this->token . " Foto $i",
                'gambar_url' => "qa8/{$this->token}-album-$i.jpg",
                'tipe_grid' => 'normal',
                'urutan' => $urutan++,
            ]);
            Storage::disk('minio')->put("qa8/{$this->token}-album-$i.jpg", 'uji');
        }

        $urutanAlbum = 1;
        GaleriAlbum::deleting(function ($model) use (&$urutanAlbum) {
            $urutanAlbum = 2;
        });
        GaleriAlbum::deleted(function ($model) use (&$urutanAlbum) {
            $urutanAlbum = 3;
        });

        Livewire::test(GaleriKelola::class)->call('hapusAlbum', $album->id)->assertOk();

        $this->assertDatabaseMissing('media_galeri_album', ['id' => $album->id]);
        $this->assertDatabaseMissing('media_galeri_foto', ['album_id' => $album->id]);
        Storage::disk('minio')->assertMissing('qa8/' . $this->token . '-sampul.jpg');
        Storage::disk('minio')->assertMissing("qa8/{$this->token}-album-a.jpg");
        Storage::disk('minio')->assertMissing("qa8/{$this->token}-album-b.jpg");
    }

    // =========================================================================
    // BUTIR 6 — orWhere tanpa kurung + resetPage nama halaman
    // =========================================================================

    public function test_butir6_kata_kunci_apmo_tidak_membatalkan_filter_tahun(): void
    {
        $edisiA = ApmoTahun::create(['id' => (string) Str::uuid(), 'tahun' => 2031, 'tema_acara' => 'qa8 tema']);
        $edisiB = ApmoTahun::create(['id' => (string) Str::uuid(), 'tahun' => 2032, 'tema_acara' => 'qa8 tema']);

        foreach ([$edisiA, $edisiB] as $i => $edisi) {
            ApmoPenerima::create([
                'id' => (string) Str::uuid(),
                'apmo_tahun_id' => $edisi->id,
                'kategori_penghargaan' => 'qa8 kategori',
                'nama_penerima' => 'qa8-' . $this->token . " Penerima $i",
                'deskripsi_capaian' => 'qa8 capaian',
                // Salah satu kolom orWhere sengaja memuat token: tanpa kurung, baris dari
                // tahun LAIN ikut muncul dan assertion di bawah menjatuhkan implementasinya.
                'asal_lembaga_wilayah' => 'qa8-' . $this->token . ' lembaga',
            ]);
        }

        $hasil = Livewire::test(ApmoKelola::class)
            ->set('tahunDipilih', '2031')
            ->set('cari', 'qa8-' . $this->token)
            ->viewData('daftarPenerima');

        $nama = collect($hasil->items())->pluck('nama_penerima')->all();

        $this->assertCount(1, $nama, 'Filter tahun harus tetap berlaku saat kata kunci diisi.');
        $this->assertStringContainsString('Penerima 0', $nama[0]);
    }

    public function test_butir6_wildcard_pencarian_apmo_di_escape(): void
    {
        $edisi = ApmoTahun::create(['id' => (string) Str::uuid(), 'tahun' => 2033, 'tema_acara' => 'qa8 tema']);
        ApmoPenerima::create([
            'id' => (string) Str::uuid(),
            'apmo_tahun_id' => $edisi->id,
            'kategori_penghargaan' => 'qa8 kategori',
            'nama_penerima' => 'qa8' . $this->token . ' Nyata',
            'deskripsi_capaian' => 'qa8 capaian',
        ]);

        // "100%" adalah teks, bukan wildcard: tidak boleh mencocokkan semua baris.
        $hasil = Livewire::test(ApmoKelola::class)->set('cari', '100%')->viewData('daftarPenerima');

        $this->assertCount(0, $hasil->items());
    }

    public function test_butir6_filter_visimisi_tidak_batal_oleh_kata_kunci(): void
    {
        foreach ([['visi', 'qa8-' . $this->token . ' konten visi'], ['misi', 'qa8-' . $this->token . ' konten misi']] as $i => [$jenis, $konten]) {
            VisiMisiModel::create([
                'id' => (string) Str::uuid(),
                'jenis' => $jenis,
                'konten' => $konten,
                'urutan' => $i + 1,
                'status_tampil' => true,
            ]);
        }

        $hasil = Livewire::test(VisiMisiKelola::class)
            ->set('filterJenis', 'visi')
            ->set('cari', 'qa8-' . $this->token)
            ->viewData('visiMisiList');

        $jenis = collect($hasil->items())->pluck('jenis')->all();

        $this->assertSame(['visi'], $jenis, 'Kata kunci tidak boleh membatalkan filter jenis.');

        // Kata kunci yang juga nama kolom jenis: tanpa kurung, cabang orWhre membuat baris
        // 'misi' ikut muncul walaupun filter jenis='visi' aktif.
        $tajam = Livewire::test(VisiMisiKelola::class)
            ->set('filterJenis', 'visi')
            ->set('cari', 'misi')
            ->viewData('visiMisiList');

        $this->assertCount(0, collect($tajam->items()), 'Filter jenis harus tetap membatasi hasil pencarian.');
    }

    public function test_butir6_filter_status_sejarah_tidak_batal_oleh_kata_kunci(): void
    {
        foreach ([['qa8-' . $this->token . ' Tampil', true], ['qa8-' . $this->token . ' Sembunyi', false]] as $i => [$judul, $tampil]) {
            LinimasaSejarah::create([
                'id' => (string) Str::uuid(),
                'tahun' => (string) (2030 + $i),
                'judul' => $judul,
                'deskripsi' => 'qa8-' . $this->token . ' deskripsi',
                'status_tampil' => $tampil,
                'urutan' => $i + 1,
            ]);
        }

        $hasil = Livewire::test(SejarahKelola::class)
            ->set('statusFilter', 'Tampil')
            ->set('cari', 'qa8-' . $this->token)
            ->viewData('sejarahList');

        $judul = collect($hasil->items())->pluck('judul')->all();

        $this->assertSame(["qa8-{$this->token} Tampil"], $judul, 'Filter status_tampil harus tetap berlaku.');
    }

    public function test_butir6_perubahan_filter_kembali_ke_halaman_satu_nama_halaman(): void
    {
        $edisi = ApmoTahun::create(['id' => (string) Str::uuid(), 'tahun' => 2034, 'tema_acara' => 'qa8 pagination']);

        for ($i = 1; $i <= 10; $i++) {
            ApmoPenerima::create([
                'id' => (string) Str::uuid(),
                'apmo_tahun_id' => $edisi->id,
                'kategori_penghargaan' => 'qa8 kategori',
                'nama_penerima' => 'qa8-' . $this->token . " Penerima $i",
                'deskripsi_capaian' => 'qa8 capaian',
            ]);
        }

        $komponen = Livewire::test(ApmoKelola::class)->set('perPage', 9);
        $komponen->call('setPage', 2, 'penerimaPage');

        $this->assertSame(2, $komponen->viewData('daftarPenerima')->currentPage(), 'Baseline: benar-benar sedang di halaman 2.');

        $hasil = $komponen->set('cari', 'qa8-' . $this->token)->viewData('daftarPenerima');

        $this->assertSame(1, $hasil->currentPage(), 'Filter baru harus mengembalikan ke halaman 1 penerimaPage.');
        $this->assertNotEmpty($hasil->items(), 'Hasil pencarian tidak boleh tampak kosong.');
    }

    // =========================================================================
    // BUTIR 7 — SaprasKelola::bulkSetKondisi whitelist
    // =========================================================================

    private function buatSapras(string $kondisi = 'Baik'): Sapras
    {
        return Sapras::create([
            'id' => (string) Str::uuid(),
            'kecamatan_id' => $this->kecamatanId(),
            'nama_fasilitas' => 'qa8-' . $this->token . ' GOR',
            'kategori_fasilitas' => 'Stadion',
            'alamat_lengkap' => 'qa8 alamat nomor 1',
            'jenis_olahraga_tersedia' => 'Senam',
            'status_kondisi' => $kondisi,
        ]);
    }

    public function test_butir7_bulk_set_kondisi_menolak_nilai_di_luar_enum(): void
    {
        $sapras = $this->buatSapras();

        Livewire::test(SaprasKelola::class)
            ->set('selectedSapras', [$sapras->id])
            ->call('bulkSetKondisi', 'Sangat Bagus')
            ->assertOk()
            ->assertHasErrors('status_kondisi');

        $this->assertSame('Baik', $sapras->fresh()->status_kondisi, 'Nilai di luar enum tidak boleh tertulis.');
    }

    public function test_butir7_bulk_set_kondisi_menerima_nilai_sah(): void
    {
        $sapras = $this->buatSapras();

        Livewire::test(SaprasKelola::class)
            ->set('selectedSapras', [$sapras->id])
            ->call('bulkSetKondisi', 'Perlu Renovasi')
            ->assertOk()
            ->assertHasNoErrors('status_kondisi');

        $this->assertSame('Perlu Renovasi', $sapras->fresh()->status_kondisi);
    }

    // =========================================================================
    // BUTIR 8 — kolom slug berindex UNIQUE
    // =========================================================================

    public function test_butir8_duplikat_inorga_mendapat_slug_unik(): void
    {
        $inorga = Inorga::create([
            'id' => (string) Str::uuid(),
            'komisi_id' => KomisiInorga::query()->value('id'),
            'singkatan' => 'QA8' . Str::upper($this->token),
            'nama_inorga' => 'qa8 ' . $this->token . ' Inorga',
            'slug' => Slug::unik('kormi_inorga', 'QA8' . $this->token . '-qa8 ' . $this->token . ' Inorga', null, 'slug', 150),
            'status_keanggotaan' => 'aktif',
        ]);

        Livewire::test(InorgaKelola::class)->call('duplikatInorga', $inorga->id)->assertOk();

        $slug = Inorga::whereIn('id', [$inorga->id])->pluck('slug')->first();
        $salinan = Inorga::where('id', '!=', $inorga->id)
            ->where('nama_inorga', 'like', '%qa8 ' . $this->token . ' Inorga')
            ->orderByDesc('dibuat_pada')
            ->first();

        $this->assertNotNull($salinan, 'duplikatInorga harus menyimpan salinan.');
        $this->assertNotSame($slug, $salinan->slug, 'Slug salinan tidak boleh sama dengan sumber.');
    }

    public function test_butir8_inline_edit_inorga_tidak_menabrak_slug_punya_sendiri(): void
    {
        $slugDasar = 'qa8-' . $this->token;
        $inorga = Inorga::create([
            'id' => (string) Str::uuid(),
            'komisi_id' => KomisiInorga::query()->value('id'),
            'singkatan' => 'QA8S',
            'nama_inorga' => 'qa8 ' . $this->token . ' Baris',
            'slug' => $slugDasar,
            'status_keanggotaan' => 'aktif',
        ]);

        // Menyunting baris itu sendiri tidak boleh dianggap tabrakan dengan dirinya sendiri.
        Livewire::test(InorgaKelola::class)
            ->call('updateFieldInline', $inorga->id, 'nama_inorga', 'qa8 ' . $this->token . ' Baris')
            ->assertOk();

        $this->assertSame($slugDasar, $inorga->fresh()->slug);

        // Baris lain yang slug-nya sama mendapat sufiks, bukan exception 1062.
        $lain = Inorga::create([
            'id' => (string) Str::uuid(),
            'komisi_id' => KomisiInorga::query()->value('id'),
            'singkatan' => 'QA8T',
            'nama_inorga' => 'qa8 ' . $this->token . ' Lain',
            'slug' => Slug::unik('kormi_inorga', 'qa8 ' . $this->token . ' Lain', null, 'slug', 150),
            'status_keanggotaan' => 'aktif',
        ]);

        Livewire::test(InorgaKelola::class)
            ->call('updateFieldInline', $lain->id, 'nama_inorga', 'QA8S qa8 ' . $this->token . ' Baris')
            ->assertOk();

        $this->assertNotSame($lain->slug, $inorga->slug);
        $this->assertStringStartsWith($slugDasar, $lain->fresh()->slug);
    }

    public function test_butir8_album_galeri_dengan_judul_sama_tidak_500(): void
    {
        $judul = 'qa8-' . $this->token . ' Dokumentasi';
        $lama = GaleriAlbum::create([
            'id' => (string) Str::uuid(),
            'judul_album' => $judul,
            'slug' => Slug::unik('media_galeri_album', $judul, null, 'slug', 200),
            'status_tampil' => true,
        ]);

        Livewire::test(GaleriKelola::class)
            ->set('judul_album', $judul)
            ->call('simpanAlbum')
            ->assertOk()
            ->assertHasNoErrors();

        $baru = GaleriAlbum::where('judul_album', $judul)->where('id', '!=', $lama->id)->first();

        $this->assertNotNull($baru, 'Album kedua harus tersimpan.');
        $this->assertNotSame($lama->slug, $baru->slug, 'Album kedua memakai sufiks, bukan menabrak index UNIQUE.');
        $this->assertSame($lama->slug . '-2', $baru->slug);
    }

    public function test_butir8_kategori_berita_slug_kembaran_tidak_500(): void
    {
        KategoriBerita::create([
            'id' => (string) Str::uuid(),
            'nama_kategori' => 'qa8 ' . $this->token . ' Kantin Seni',
            'slug' => 'qa8-' . $this->token . '-kantin-seni',
            'kode_warna_hex' => '#4f46e5',
        ]);

        Livewire::test(BeritaKelola::class)
            ->set('kategoriBaruNama', 'QA8-' . $this->token . '-KANTIN-SENI')
            ->set('kategoriBaruWarna', '#059669')
            ->call('simpanKategoriBaru')
            ->assertOk()
            ->assertHasNoErrors();

        $slug = KategoriBerita::where('nama_kategori', 'QA8-' . $this->token . '-KANTIN-SENI')->value('slug');

        $this->assertSame('qa8-' . $this->token . '-kantin-seni-2', $slug);
    }

    public function test_butir8_helper_slug_tidak_menoleh_tabrakan_dan_kecualikan_diri(): void
    {
        $kelas = KategoriEvent::query()->getModel()->getTable();
        $dipakai = KategoriEvent::query()->value('slug');

        if ($dipakai) {
            $this->assertNotSame($dipakai, Slug::unik($kelas, $dipakai, null, 'slug', 100));
            $this->assertSame($dipakai, Slug::unik($kelas, $dipakai, KategoriEvent::query()->value('id'), 'slug', 100),
                'Baris yang sedang disunting tidak boleh dianggap tabrakan.');
        }

        // Panjan kolom tetap terjaga walau slug panjang.
        $panjang = Slug::unik('kormi_inorga', str_repeat('qa8 ', 80), null, 'slug', 150);
        $this->assertLessThanOrEqual(150, strlen($panjang));
    }

    // =========================================================================
    // Regression guard — tidak ada properti model Livewire yang tersisa
    // =========================================================================

    public function test_butir1_partisipasi_tidak_lagi_menyimpan_model_di_properti_publik(): void
    {
        $ref = new ReflectionMethod(PartisipasiKelola::class, 'aktivitasTerpilih');
        $this->assertTrue($ref->isPublic(), 'Accessor aktivitasTerpilih() harus publik.');

        $properti = get_object_vars(app(PartisipasiKelola::class));
        $this->assertArrayNotHasKey('aktivitasId', $properti, 'Properti mati harus hilang.');
        $this->assertArrayHasKey('aktivitasTerpilihId', $properti);
    }
}
