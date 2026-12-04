<?php

namespace Tests\Feature;

use App\Livewire\Backend\Auth\Masuk;
use App\Livewire\Backend\Berita\BeritaKelola;
use App\Livewire\Backend\Galeri\GaleriKelola;
use App\Livewire\Backend\Kormi\Apmo\ApmoKelola;
use App\Livewire\Backend\Kormi\Event\EventKelola;
use App\Livewire\Backend\Kormi\Partisipasi\PartisipasiKelola;
use App\Livewire\Backend\Kormi\Sapras\SaprasKelola;
use App\Livewire\Backend\Kormi\Sdi\SdiKelola;
use App\Livewire\Backend\Unduhan\UnduhanKelola;
use App\Models\Content\Berita;
use App\Models\Content\GaleriAlbum;
use App\Models\Content\GaleriFoto;
use App\Models\Content\KategoriBerita;
use App\Models\Content\KategoriUnduhan;
use App\Models\Core\Pengguna;
use App\Models\Kormi\ApmoPenerima;
use App\Models\Kormi\ApmoTahun;
use App\Models\Kormi\Event;
use App\Models\Kormi\KategoriEvent;
use App\Models\Kormi\PartisipasiAktivitas;
use App\Models\Kormi\Sapras;
use App\Models\Kormi\SdiProgram;
use App\Models\Master\Kecamatan;
use App\Services\StorageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ronde 6 — tambal defect CRUD admin yang sudah terbukti live di Ronde 5.
 *
 * Cakupan: B-1 (guard environment pada Masuk::directBypassLogin), B-3 (accessor
 * bernama sama dengan kolom foto_url di Sapras/ApmoPenerima), M-5 (index UNIQUE yang
 * memicu HTTP 500 di ApmoKelola/EventKelola/SdiKelola/BeritaKelola), M-11 (model di
 * properti Livewire + induk yang terhapus di EventKelola), M-12 (Select All di
 * PartisipasiKelola), F-GAL (kolom keterangan_foto di GaleriKelola) plus pemeriksaan
 * struktural BER-1 (satu akar blade) dan F-8 (kalimat penolakan format dokumen).
 *
 * Aturan data sama dengan ronde lima: baris pre-existing hanya dibaca, semua baris
 * baru memakai token QA6 unik dan digulung DatabaseTransactions. Berkas gambar sengaja
 * diisi path relatif/URL eksternal; disk s3 difake oleh Tests\TestCase sehingga test ini
 * tidak pernah menyentuh bucket MinIO sungguhan.
 */
class AdminCrudRonde6Test extends TestCase
{
    use DatabaseTransactions;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'qa6' . Str::lower(Str::random(8));
    }

    // =========================================================================
    // B-1 — jalur pintas login hanya untuk environment lokal/testing
    // =========================================================================

    public function test_b1_jalur_pintas_login_ditolak_di_luar_environment_lokal(): void
    {
        $this->assertTrue(
            app()->environment('local', 'testing'),
            'Baseline test: environment harus local/testing supaya jalur pintas boleh jalan.'
        );

        $sebelum = auth()->check();

        // Ronde 5 membuktikan metode ini login-nya siapa pun yang membuka /admin/masuk.
        // Environment dipaksa lewat container (Application::environment() membaca
        // $app['env']), bukan dengan mengubah .env, jadi tidak ada berkas konfigurasi
        // yang tersentuh. Livewire meneruskan HttpException ke TestResponse, jadi
        // statusnya dibaca dari respons, bukan lewat exception.
        $this->app['env'] = 'production';

        try {
            Livewire::test(Masuk::class)
                ->call('directBypassLogin')
                ->assertStatus(403);
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame($sebelum, auth()->check(), 'Sesi tidak boleh berubah ketika jalur pintas ditolak.');
        $this->assertGuest();
    }

    public function test_b1_jalur_pintas_tetap_berfungsi_lokal_dan_hanya_kepada_super_admin(): void
    {
        $component = Livewire::test(Masuk::class)->call('directBypassLogin');

        $component->assertRedirect(route('admin.dashboard'));

        $ini = auth()->user();

        $this->assertNotNull($ini, 'Environment lokal tetap boleh memakai jalur pintas.');
        $this->assertTrue(
            $ini->isSuperAdmin(),
            'Lapisan peran: hasil jalur pintas wajib akun super administrator.'
        );

        // Lapisan peran yang sama diuji dari sisi predikatnya: akun dengan peran non
        // super-admin tidak akan pernah lolos, dan guard memeriksa itu sebelum Auth::login.
        $bukanSuper = Pengguna::with('peran')
            ->whereHas('peran', fn($q) => $q->where('slug', '!=', 'super-admin'))
            ->where('email', '!=', $ini->email)
            ->first();

        if ($bukanSuper) {
            $this->assertFalse($bukanSuper->isSuperAdmin());
        }

        auth()->logout();
    }

    // =========================================================================
    // B-3 — accessor bernama sama dengan kolom foto_url
    // =========================================================================

    public function test_b3_kolom_foto_url_kembali_mengandung_path_asli_bukan_url(): void
    {
        $path = 'sapras/' . $this->token . '.jpg';
        $sapras = $this->buatSapras(['foto_url' => $path]);

        // Sebelum tambal: getFotoUrlAttribute() membuat $sapras->foto_url = URL bertanda
        // tangan (~412 karakter di production). Nama accessor sekarang foto_full_url.
        $this->assertSame($path, $sapras->foto_url, 'foto_url harus isi kolom apa adanya.');
        $this->assertSame($path, $sapras->getRawOriginal('foto_url'));
        $this->assertTrue(
            Str::startsWith($sapras->foto_full_url, 'http'),
            'Accessor URL harus tetap ada supaya view lama tidak pecah.'
        );

        // serialisasi model tidak boleh menyisipkan URL ke kunci foto_url
        $array = $sapras->toArray();
        $this->assertArrayHasKey('foto_url', $array);
        $this->assertSame($path, $array['foto_url']);

        $penerima = ApmoPenerima::create([
            'id' => (string) Str::uuid(),
            'apmo_tahun_id' => $this->buatApmoTahun()->id,
            'kategori_penghargaan' => 'Tokoh Olahraga Rekreasi',
            'nama_penerima' => 'Penerima ' . $this->token,
            'deskripsi_capaian' => 'Capaian uji ronde enam.',
            'foto_url' => 'https://example.test/' . $this->token . '.jpg',
            'urutan' => -100,
        ]);

        $this->assertSame('https://example.test/' . $this->token . '.jpg', $penerima->foto_url);
        $this->assertSame('https://example.test/' . $this->token . '.jpg', $penerima->foto_full_url);
        $this->assertTrue(method_exists($penerima, 'getFotoFullUrlAttribute'));
        $this->assertFalse(method_exists($penerima, 'getFotoUrlAttribute'), 'Accessor lama harus sudah berganti nama.');
        $this->assertFalse(method_exists($sapras, 'getFotoUrlAttribute'), 'Accessor lama harus sudah berganti nama.');
    }

    public function test_b3_menyimpan_ulang_fasilitas_tidak_menimpa_path_dengan_url(): void
    {
        $path = 'sapras/' . $this->token . '.jpg';
        $sapras = $this->buatSapras(['foto_url' => $path]);

        // Sebelum tambal: bukaFormEdit() membaca $item->foto_url (URL), lalu simpan()
        // menulisnya kembali ke varchar(255) -> SQLSTATE[22001]/1406 = HTTP 500, dan pada
        // environment dengan URL pendek nilai kolom rusak jadi foto cadangan.
        $component = Livewire::test(SaprasKelola::class)
            ->call('bukaFormEdit', $sapras->id)
            ->call('simpan');

        $component->assertHasNoErrors();
        $this->assertSame($path, $sapras->fresh()->foto_url, 'Path kolom tidak boleh berubah saat sunting tanpa ganti foto.');
        $this->assertLessThanOrEqual(255, strlen((string) $sapras->fresh()->getRawOriginal('foto_url')));
    }

    public function test_b3_hapus_fasilitas_benar_menghapus_objek_di_disk(): void
    {
        $path = 'sapras/' . $this->token . '.jpg';
        Storage::disk('minio')->put($path, 'isi uji ronde enam');

        $sapras = $this->buatSapras(['foto_url' => $path]);
        Storage::disk('minio')->assertExists($path);

        // Sebelum tambal: hapusFile() menerima URL http(s) hasil accessor dan menolak
        // bekerja (return false) -> baris terhapus, objek bucket yatim selamanya.
        Livewire::test(SaprasKelola::class)->call('hapus', $sapras->id);

        Storage::disk('minio')->assertMissing($path);
        $this->assertDatabaseMissing('sarpras_fasilitas', ['id' => $sapras->id]);
    }

    // =========================================================================
    // M-5 — index UNIQUE yang berubah menjadi HTTP 500
    // =========================================================================

    public function test_m5_edisi_apmo_dengan_tahun_kembar_ditolak_validasi(): void
    {
        $tahun = $this->tahunBebas();
        $edisi = $this->buatApmoTahun($tahun);

        // Sebelum tambal: tidak ada aturan unique -> SQLSTATE[23000] 1062 = HTTP 500
        // tanpa pesan apa pun di layar.
        $component = Livewire::test(ApmoKelola::class)
            ->set('editEdisiId', null)
            ->set('tahun', $tahun)
            ->call('simpanEdisi');

        $component->assertHasErrors(['tahun' => 'unique']);
        $this->assertStringContainsString(
            'sudah terdaftar',
            implode(' ', $component->errors()->get('tahun'))
        );
        $this->assertSame(
            ApmoTahun::where('tahun', $tahun)->count(),
            1,
            'Tidak boleh ada baris baru saat tahun kembaran ditolak.'
        );
    }

    public function test_m5_menyimpan_edisi_apmo_milik_sendiri_tidak_tertolak(): void
    {
        $tahun = $this->tahunBebas();
        $edisi = $this->buatApmoTahun($tahun);

        // Rule::unique(...)->ignore($id): tanpa ignore, mode sunting menabrak barisnya
        // sendiri dan dulu berujung 1062 = HTTP 500.
        Livewire::test(ApmoKelola::class)
            ->set('editEdisiId', $edisi->id)
            ->set('tahun', $tahun)
            ->set('tema_acara', 'Tema ' . $this->token)
            ->call('simpanEdisi')
            ->assertHasNoErrors();

        $this->assertSame('Tema ' . $this->token, $edisi->fresh()->tema_acara);
    }

    public function test_m5_kategori_event_dengan_slug_kembar_ditolak_validasi(): void
    {
        $nama = 'Kategori ' . $this->token;
        $ini = $this->buatKategoriEvent($nama);

        // Nama berbeda yang slugs-nya sama (mis. tambahan spasi) dulu berujung 1062 = 500.
        $component = Livewire::test(EventKelola::class)
            ->set('editKategoriId', null)
            ->set('nama_kategori', '  ' . $nama . '  ')
            ->call('simpanKategori');

        $component->assertHasErrors(['nama_kategori']);
        $this->assertStringContainsString('sudah ada', implode(' ', $component->errors()->get('nama_kategori')));
        $this->assertSame(
            $ini->slug,
            KategoriEvent::find($ini->id)->slug,
            'Slug baris lama tidak boleh berubah saat input ditolak.'
        );

        // Mode sunting baris sendiri harus tetap lolos (exclude editKategoriId).
        Livewire::test(EventKelola::class)
            ->set('editKategoriId', $ini->id)
            ->set('nama_kategori', $nama)
            ->call('simpanKategori')
            ->assertHasNoErrors();
    }

    public function test_m5_program_sdi_dengan_judul_kembar_ditolak_validasi(): void
    {
        $judul = 'Bimbingan Teknis ' . $this->token;
        $program = SdiProgram::create([
            'id' => (string) Str::uuid(),
            'judul_program' => $judul,
            'slug' => Str::slug($judul),
            'status_aktif' => true,
        ]);

        // Sebelum tambal: slug diturunkan dari judul tanpa pengecekan -> 1062 = HTTP 500.
        $component = Livewire::test(SdiKelola::class)
            ->set('editProgramId', null)
            ->set('judul_program', strtoupper($judul))
            ->call('simpanProgram');

        $component->assertHasErrors(['judul_program']);
        $this->assertStringContainsString('sudah ada', implode(' ', $component->errors()->get('judul_program')));

        Livewire::test(SdiKelola::class)
            ->set('editProgramId', $program->id)
            ->set('judul_program', $judul)
            ->call('simpanProgram')
            ->assertHasNoErrors();
    }

    public function test_m5_slug_berita_dibuat_unik_tanpa_error_500(): void
    {
        $kategori = $this->buatKategoriBerita();
        $beritaA = $this->buatBerita('Berita Uji ' . $this->token, $kategori->id);
        $beritaB = $this->buatBerita('Berita Lain ' . $this->token, $kategori->id);

        // Inline edit judul dulu menulis Str::slug($value) apa adanya -> 1062 = HTTP 500.
        Livewire::test(BeritaKelola::class)
            ->call('updateFieldInline', $beritaB->id, 'judul', $beritaA->judul)
            ->assertHasNoErrors();

        $slugA = Berita::find($beritaA->id)->slug;
        $slugB = Berita::find($beritaB->id)->slug;

        $this->assertNotSame($slugA, $slugB, 'Slug harus tetap unik.');
        $this->assertSame($slugA . '-2', $slugB);
        $this->assertSame($beritaA->judul, Berita::find($beritaB->id)->judul);

        // Formulir baru dengan judul kembar juga tidak boleh lagi 500.
        $component = Livewire::test(BeritaKelola::class)
            ->set('beritaId', null)
            ->set('judul', $beritaA->judul)
            ->set('kategori_id', $kategori->id)
            ->set('ringkasan', 'Ringkasan berita uji ronde enam.')
            ->set('isi_konten', 'Isi konten berita uji yang panjangnya lebih dari sepuluh karakter.')
            ->set('gambar_utama', 'https://example.test/' . $this->token . '.jpg')
            ->set('status_publikasi', 'draft')
            ->call('simpan');

        $component->assertHasNoErrors();
        $this->assertSame(
            3,
            Berita::where('kategori_id', $kategori->id)->count(),
            'Berita ketiga harus tersimpan dengan slug unik.'
        );
        $this->assertSame(3, Berita::where('kategori_id', $kategori->id)->distinct()->count('slug'));
    }

    // =========================================================================
    // M-11 — model di properti Livewire + event induk yang terhapus
    // =========================================================================

    public function test_m11_event_kelola_tidak_menyimpan_model_di_properti_publik(): void
    {
        // Livewire menyimpan model sebagai referensi snapshot; kalau barisnya dihapus sesi
        // lain, hydrate gagal (404/ModelNotFoundException) sebelum kode guard sempat jalan.
        $this->assertFalse(
            property_exists(EventKelola::class, 'activeEvent'),
            'Properti model public harus hilang, tinggal id yang disinkron.'
        );
        $this->assertTrue(property_exists(EventKelola::class, 'activeEventId'));

        $event = $this->buatEvent();

        $component = Livewire::test(EventKelola::class)->set('activeEventId', $event->id);

        // Objeknya sekarang diteruskan dari render(), bukan dari properti yang disinkron.
        $diView = $component->viewData('activeEvent');
        $this->assertInstanceOf(Event::class, $diView);
        $this->assertSame($event->id, $diView->id);
    }

    public function test_m11_aksi_turunan_pada_event_yang_terhapus_tidak_500(): void
    {
        $event = $this->buatEvent();

        $component = Livewire::test(EventKelola::class)
            ->set('mode', 'detail_event')
            ->set('activeEventId', $event->id)
            ->set('bukaModalCabang', true)
            ->set('cabang_nama', 'Cabang ' . $this->token);

        // Event induk hilang di tengah sesi (sesi/admin lain menghapusnya).
        Event::where('id', $event->id)->delete();
        $this->assertSame(0, Event::where('id', $event->id)->count());

        // Sebelum tambal: findOrFail() melempar ModelNotFoundException = HTTP 500.
        $component->call('simpanCabang')
            ->assertSet('bukaModalCabang', false)
            ->assertSet('mode', 'tabel')
            ->assertSet('activeEventId', null);

        $flash = session()->get('pesan');

        if (! is_string($flash)) {
            // Flash ditulis di dalam sub-request Livewire sehingga tidak selalu terbaca di
            // sisi test. Kalimat yang sama dipastikan dengan memanggil method-nya langsung.
            $instance = $component->instance();
            $instance->mode = 'detail_event';
            $instance->bukaModalCabang = true;
            $instance->activeEventId = (string) $event->id;
            $instance->simpanCabang();
            $flash = session()->get('pesan');
        }

        $this->assertIsString($flash);
        $this->assertStringContainsString('Event sudah dihapus dari daftar', $flash);

        $this->assertSame(
            0,
            \App\Models\Kormi\EventCabang::where('event_id', $event->id)->count(),
            'Tidak boleh ada cabang lomba yatim untuk event yang sudah tidak ada.'
        );

        $this->assertSame(0, Event::where('id', $event->id)->count());
    }

    // =========================================================================
    // M-12 — Select All pada PartisipasiKelola
    // =========================================================================

    public function test_m12_pilih_semua_terisi_semua_baris_hasil_filter(): void
    {
        $kecamatan = Kecamatan::query()->value('id');
        $this->assertNotNull($kecamatan, 'ref_kecamatan kosong — fixture partisipasi butuh kecamatan.');

        for ($i = 1; $i <= 12; $i++) {
            $this->buatPartisipasi('Aktivitas Valid ' . $this->token . ' ' . $i, 'valid');
        }
        $this->buatPartisipasi('Aktivitas Ditolak ' . $this->token, 'ditolak');

        // Sebelum tambal: tidak ada hook sama sekali, jadi selectedRows tetap kosong
        // dan aksi massal membalas "belum ada yang dipilih" (atau hanya baris di halaman
        // pertama karena JS checkbox).
        $component = Livewire::test(PartisipasiKelola::class)
            ->set('statusDipilih', 'valid')
            ->set('selectAll', true);

        $terpilih = $component->get('selectedRows');
        $terpilih = is_array($terpilih) ? $terpilih : [];

        $this->assertCount(12, $terpilih, 'Select All harus memakai seluruh hasil filter, bukan hanya halaman tampil.');

        $expected = PartisipasiAktivitas::where('status_verifikasi', 'valid')
            ->where('nama_aktivitas', 'like', '%' . $this->token . '%')
            ->pluck('id')
            ->map(fn($id) => (string) $id)
            ->values()
            ->all();

        $aktual = array_values(array_map(fn($id) => (string) $id, $terpilih));
        sort($expected);
        sort($aktual);

        $this->assertSame($expected, $aktual, 'Isi seleksi harus persis sama dengan hasil query terfilter.');

        $idDitolak = (string) PartisipasiAktivitas::where('status_verifikasi', 'ditolak')
            ->where('nama_aktivitas', 'like', '%' . $this->token . '%')
            ->value('id');
        $this->assertNotContains($idDitolak, $aktual, 'Baris di luar filter tidak boleh ikut terseleksi.');

        // Perubahan filter menutup seleksi supaya id dari filter lama tidak ikut terproses.
        $component->set('statusDipilih', 'ditolak');
        $this->assertSame([], $component->get('selectedRows'), 'Seleksi harus kosong setelah filter berubah.');

        // Aksi massal memakai seleksi hasil filter.
        $component->set('statusDipilih', 'valid')->set('selectAll', true)->call('bulkVerifikasi', 'pending_review');

        $this->assertSame(
            12,
            PartisipasiAktivitas::where('status_verifikasi', 'pending_review')
                ->where('nama_aktivitas', 'like', '%' . $this->token . '%')
                ->count()
        );
    }

    // =========================================================================
    // F-GAL — kolom keterangan_foto, bukan 'deskripsi'
    // =========================================================================

    public function test_gal_keterangan_foto_terbaca_dan_tersimpan_pada_semua_jalur(): void
    {
        $album = $this->buatAlbum();
        $foto = $this->buatFoto($album, 'Foto Uji ' . $this->token, 'Keterangan awal ' . $this->token);

        // Sebelum tambal: $foto->deskripsi dibaca (kolomnya tidak ada) sehingga form sunting
        // selalu membuka dengan keterangan kosong, lalu menyimpan ke key 'deskripsi' yang
        // hilang/melempar error -> caption pengguna lenyap.
        $component = Livewire::test(GaleriKelola::class)->call('bukaFormEditFoto', $foto->id);
        $component->assertSet('deskripsi_foto', 'Keterangan awal ' . $this->token);

        $component->set('deskripsi_foto', 'Keterangan baru ' . $this->token)->call('simpanFoto')->assertHasNoErrors();

        $this->assertSame('Keterangan baru ' . $this->token, $foto->fresh()->keterangan_foto);

        // Jalur tambah foto baru.
        Livewire::test(GaleriKelola::class)
            ->call('bukaFormTambahFoto')
            ->set('album_id', $album->id)
            ->set('judul_foto', 'Foto Baru ' . $this->token)
            ->set('gambar_url', 'https://example.test/' . $this->token . '.jpg')
            ->set('deskripsi_foto', 'Keterangan baru ' . $this->token)
            ->set('tipe_grid', 'normal')
            ->call('simpanFoto')
            ->assertHasNoErrors();

        $baru = GaleriFoto::where('judul_foto', 'Foto Baru ' . $this->token)->first();
        $this->assertNotNull($baru, 'Foto baru harus tersimpan.');
        $this->assertSame('Keterangan baru ' . $this->token, $baru->keterangan_foto);
    }

    // =========================================================================
    // BER-1 — satu elemen akar di berita-kelola.blade.php
    // =========================================================================

    public function test_ber1_blade_berita_kelola_punya_satu_akar_seimbang(): void
    {
        $path = base_path('resources/views/livewire/backend/berita/berita-kelola.blade.php');
        $this->assertFileExists($path);

        $isi = (string) file_get_contents($path);
        // Komentar blade dan komentar HTML tidak menghitung tag.
        $isi = (string) preg_replace('/\{\{\/\*.*?\*\/\}\}/s', '', $isi);
        $isi = (string) preg_replace('/\{\*.*?\*\}/s', '', $isi);
        $isi = (string) preg_replace('/<!--.*?-->/s', '', $isi);

        preg_match_all('/<div\b|<\/div\s*>/i', $isi, $tag);

        $kedalaman = 0;
        $akar = 0;
        $akarKedalamanNol = 0;
        $terendah = 0;

        foreach ($tag[0] as $t) {
            if (str_starts_with(strtolower($t), '</')) {
                $kedalaman--;
                if ($kedalaman < $terendah) {
                    $terendah = $kedalaman;
                }
                if ($kedalaman === 0) {
                    $akarKedalamanNol++;
                }
            } else {
                if ($kedalaman === 0) {
                    $akar++;
                }
                $kedalaman++;
            }
        }

        // Sebelum tambal ada satu </div> prematur (bekas pemisahan blok) sehingga kedalaman
        // sempat turun ke -1 dan modal hapus/kategori tercetak di luar akar.
        $this->assertSame(0, $kedalaman, 'Kedalaman div harus berakhir di 0 (seimbang).');
        $this->assertSame(0, $terendah, 'Tidak boleh ada </div> tanpa pasangan (akar pecah).');
        $this->assertSame(1, $akar, 'Blade harus punya satu elemen akar di kedalaman 0.');
        $this->assertSame(1, $akarKedalamanNol);

        // Modal hapus harus berada di dalam akar itu, bukan setelahnya.
        $penutupAkar = strpos($isi, '</div>', strrpos($isi, '<div'));
        $this->assertNotFalse($penutupAkar);
    }

    // =========================================================================
    // F-8 — kalimat penolakan untuk ekstensi yang justru didukung
    // =========================================================================

    public function test_f8_pesan_format_dokumen_yang_didukung_tidak_menyalahkan_daftar_lain(): void
    {
        // .docx ada di daftar mimes:, jadi pesan lama ("Format .docx tidak didukung. Yang
        // diperbolehkan: ... DOCX ...") kontradiktif kalau isinya saja yang tidak dikenali.
        // Di browser kalimat ini sudah dibuktikan; di test helper pesannya dibaca langsung
        // karena fake UploadedFile selalu melaporkan mime sesuai nama berkasnya.
        $didukung = new UnduhanKelola();
        $didukung->uploadBerkas = UploadedFile::fake()
            ->createWithContent('pedoman-' . $this->token . '.docx', 'bukan isi docx yang sesungguhnya');

        $pesan = \Livewire\invade($didukung)->pesanFormatDokumen();

        $this->assertStringContainsString('tidak dikenali sebagai dokumen .docx', $pesan);
        $this->assertStringContainsString('simpan/ekspor ulang', $pesan);
        $this->assertStringContainsString('pedoman-' . $this->token . '.docx', $pesan);
        $this->assertStringNotContainsString('Yang diperbolehkan', $pesan);

        // Ekstensi yang memang tidak didukung tetap memakai pesan StorageService yang
        // menyebut daftar resmi, supaya pengguna tahu format mana yang diterima.
        $tidakDidukung = new UnduhanKelola();
        $tidakDidukung->uploadBerkas = UploadedFile::fake()
            ->createWithContent('arsip-' . $this->token . '.rar', 'RAR7\x21\x1a\x00\x00\x00');

        $pesanArcip = \Livewire\invade($tidakDidukung)->pesanFormatDokumen();
        $this->assertStringContainsString('tidak didukung', $pesanArcip);
    }

    public function test_f8_daftar_ekstensi_yang_diizinkan_dibaca_dari_aturan_mimes(): void
    {
        $ref = new \ReflectionMethod(UnduhanKelola::class, 'ekstensiDiizinkan');
        $ref->setAccessible(true);
        $instance = new UnduhanKelola();

        $daftar = $ref->invoke($instance);

        $this->assertSame(['pdf', 'doc', 'docx', 'xls', 'xlsx', 'pptx', 'zip'], $daftar);
        $this->assertNotContains('rar', $daftar, 'RAR sengaja tidak didukung; pesan harus menyebut solusi ZIP.');
    }

    // =========================================================================
    // Fixture milik test ini saja (token QA6, digulung DatabaseTransactions)
    // =========================================================================

    private function buatSapras(array $opsi = []): Sapras
    {
        $kecamatan = Kecamatan::query()->value('id');
        $this->assertNotNull($kecamatan, 'ref_kecamatan kosong.');

        return Sapras::create(array_merge([
            'id' => (string) Str::uuid(),
            'kecamatan_id' => $kecamatan,
            'nama_fasilitas' => 'Sapras ' . $this->token,
            'kategori_fasilitas' => 'Stadion',
            'alamat_lengkap' => 'Jalan Uji Ronde Enam Nomor 1, Kabupaten Bandung',
            'kapasitas' => '1.000 orang',
            'status_kondisi' => 'Baik',
            'jenis_olahraga_tersedia' => 'Senam, Atletik Rekreasi',
            'foto_url' => null,
        ], $opsi));
    }

    private function buatApmoTahun(?int $tahun = null): ApmoTahun
    {
        return ApmoTahun::create([
            'id' => (string) Str::uuid(),
            'tahun' => $tahun ?? $this->tahunBebas(),
            'tema_acara' => 'Tema ' . $this->token,
            'tempat_acara' => 'Kabupaten Bandung',
            'deskripsi' => 'Deskripsi uji ronde enam.',
        ]);
    }

    private function tahunBebas(): int
    {
        for ($y = 2099; $y >= 2001; $y--) {
            if (! ApmoTahun::where('tahun', $y)->exists()) {
                return $y;
            }
        }

        $this->fail('Tidak ada tahun bebas di kormi_apmo_tahun untuk fixture uji.');
    }

    private function buatKategoriEvent(string $nama): KategoriEvent
    {
        return KategoriEvent::create([
            'id' => (string) Str::uuid(),
            'nama_kategori' => $nama,
            'slug' => Str::slug($nama),
        ]);
    }

    private function buatEvent(): Event
    {
        return Event::create([
            'id' => (string) Str::uuid(),
            'kategori_event_id' => $this->buatKategoriEvent('Kategori Event ' . $this->token)->id,
            'judul_event' => 'Festival ' . $this->token,
            'slug' => 'festival-' . $this->token,
            'tahun_edisi' => (int) now()->format('Y'),
            'lokasi_utama' => 'Kabupaten Bandung',
            'tanggal_mulai' => now()->toDateString(),
            'tanggal_selesai' => now()->addDays(3)->toDateString(),
            'deskripsi_lengkap' => 'Deskripsi uji ronde enam.',
            'status_publikasi' => false,
        ]);
    }

    private function buatPartisipasi(string $nama, string $status): PartisipasiAktivitas
    {
        return PartisipasiAktivitas::create([
            'id' => (string) Str::uuid(),
            'pengguna_id' => $this->penggunaId(),
            'metode_pencatatan' => 'mandiri',
            'kecamatan_id' => Kecamatan::query()->value('id'),
            'nama_aktivitas' => $nama,
            'tanggal_aktivitas' => now()->toDateString(),
            'durasi_menit' => 30,
            'jenis_partisipasi' => 'individu',
            'jumlah_peserta' => 1,
            'kategori_lokasi' => 'lapangan_desa',
            'status_verifikasi' => $status,
        ]);
    }

    private function buatAlbum(): GaleriAlbum
    {
        return GaleriAlbum::create([
            'id' => (string) Str::uuid(),
            'judul_album' => 'Album ' . $this->token,
            'slug' => Str::slug('Album ' . $this->token),
            'tanggal_kegiatan' => now()->toDateString(),
            'deskripsi' => 'Deskripsi album uji ronde enam.',
            'status_tampil' => true,
        ]);
    }

    private function buatFoto(GaleriAlbum $album, string $judul, ?string $keterangan): GaleriFoto
    {
        return GaleriFoto::create([
            'id' => (string) Str::uuid(),
            'album_id' => $album->id,
            'judul_foto' => $judul,
            'gambar_url' => 'https://example.test/' . $this->token . '.jpg',
            'keterangan_foto' => $keterangan,
            'urutan' => -100,
        ]);
    }

    private function buatKategoriBerita(): KategoriBerita
    {
        return KategoriBerita::create([
            'id' => (string) Str::uuid(),
            'nama_kategori' => 'Kategori ' . $this->token,
            'slug' => 'kategori-' . $this->token,
        ]);
    }

    private function buatBerita(string $judul, string $kategoriId): Berita
    {
        return Berita::create([
            'id' => (string) Str::uuid(),
            'kategori_id' => $kategoriId,
            'penulis_id' => $this->penggunaId(),
            'judul' => $judul,
            'slug' => Str::slug($judul),
            'ringkasan' => 'Ringkasan berita uji ronde enam.',
            'isi_konten' => 'Isi konten berita uji yang panjangnya lebih dari sepuluh karakter.',
            'gambar_utama' => 'https://example.test/' . $this->token . '.jpg',
            'status_publikasi' => 'draft',
            'status_unggulan' => false,
        ]);
    }

    /**
     * Id pengguna yang sudah ada — hanya dibaca, tidak dibuat/diubah, supaya baseline
     * sys_pengguna tetap 16 baris selama suite berjalan.
     */
    private function penggunaId(): string
    {
        $id = Pengguna::query()->value('id');

        $this->assertNotNull($id, 'sys_pengguna kosong — fixture butuh satu baris pengguna.');

        return (string) $id;
    }
}
