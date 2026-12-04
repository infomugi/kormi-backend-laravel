<?php

namespace Tests\Feature;

use App\Livewire\Backend\Berita\BeritaKelola;
use App\Livewire\Backend\Galeri\GaleriKelola;
use App\Livewire\Backend\Pengaturan\MenuKelola;
use App\Livewire\Backend\Pengaturan\PengaturanKelola;
use App\Livewire\Backend\Unduhan\UnduhanKelola;
use App\Models\Content\Berita;
use App\Models\Content\GaleriAlbum;
use App\Models\Content\GaleriFoto;
use App\Models\Content\KategoriBerita;
use App\Models\Content\KategoriUnduhan;
use App\Models\Content\Unduhan;
use App\Models\Core\Menu;
use App\Models\Core\Pengguna;
use App\Support\Pencarian;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ronde 5 — tambal defect CRUD admin.
 *
 * Cakupan: SRCH-1 (pencarian galeri/unduhan/menu), VAL-1 (inline edit + validasi
 * MenuKelola), VAL-2 (pesan validasi PengaturanKelola), BER-3 (copy flash status
 * BeritaKelola) dan GAL-2 (aksi massal tanpa pilihan).
 *
 * Semua baris yang dibuat adalah fixture bertoken unik milik test ini dan digulung
 * kembali oleh DatabaseTransactions. Baris pre-existing hanya dibaca (mis. id penulis)
 * dan tidak pernah diubah. Berkas gambar/path sengaja diisi URL luar supaya render tidak
 * memanggil bucket MinIO.
 */
class AdminPencarianDanValidasiCrudTest extends TestCase
{
    use DatabaseTransactions;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = 'qar5' . Str::lower(Str::random(8));
    }

    // =========================================================================
    // SRCH-1 — kolom pencarian harus kolom yang benar-benar ada di tabel
    // =========================================================================

    public function test_srch1_pencarian_foto_galeri_tidak_lagi_error_500(): void
    {
        $album = $this->buatAlbum();
        $foto = $this->buatFoto($album, 'Foto Uji ' . $this->token, 'Keterangan ' . $this->token);

        // Sebelum tambal: kolom 'deskripsi' tidak ada di media_galeri_foto sehingga
        // query melempar SQLSTATE[42S22] dan permintaan Livewire berbalas HTTP 500.
        Livewire::test(GaleriKelola::class)
            ->set('cari', $this->token)
            ->assertSet('cari', $this->token)
            ->assertSee($foto->judul_foto);
    }

    public function test_srch1_pencarian_album_galeri_hanya_pakai_kolom_yang_ada(): void
    {
        $album = $this->buatAlbum('Album Uji ' . $this->token, 'Deskripsi album ' . $this->token);

        // Sebelum tambal: cabang album menyebut kolom 'lokasi' yang tidak ada di
        // media_galeri_album.
        Livewire::test(GaleriKelola::class)
            ->set('tabAktif', 'album')
            ->set('cari', $this->token)
            ->assertSee($album->judul_album);
    }

    public function test_srch1_pencarian_unduhan_tidak_lagi_error_500(): void
    {
        $unduhan = $this->buatUnduhan('Dokumen Uji ' . $this->token);

        // Sebelum tambal: cabang unduhan menyaring 'deskripsi_singkat' yang tidak ada
        // di media_unduhan.
        Livewire::test(UnduhanKelola::class)
            ->set('cari', $this->token)
            ->assertSee($unduhan->judul_dokumen);
    }

    public function test_srch1_wildcard_sql_tidak_mencocokkan_semua_baris(): void
    {
        $album = $this->buatAlbum();
        $foto = $this->buatFoto($album, 'FotoWildcard ' . $this->token);

        // '%' dan '_' adalah wildcard LIKE. Tanpa escaping, satu karakter '%' sudah
        // cukup untuk menampilkan seluruh isi tabel.
        foreach (['%', '_', '%_%', 'x%', $this->token . '%'] as $term) {
            Livewire::test(GaleriKelola::class)
                ->set('cari', $term)
                ->assertDontSee($foto->judul_foto);
        }

        $unduhan = $this->buatUnduhan('DokumenWildcard ' . $this->token);

        Livewire::test(UnduhanKelola::class)
            ->set('cari', '%')
            ->assertDontSee($unduhan->judul_dokumen);

        // Kontrol: term biasa tetap menemukan baris yang sama.
        Livewire::test(UnduhanKelola::class)
            ->set('cari', $unduhan->judul_dokumen)
            ->assertSee($unduhan->judul_dokumen);
    }

    public function test_srch1_pencarian_satu_karakter_tetap_aman_dan_menyaring(): void
    {
        $album = $this->buatAlbum();
        $foto = $this->buatFoto($album, 'FotoSatu ' . $this->token);

        // Satu karakter bebas (termasuk tanda kutip) tidak boleh menjatuhkan query.
        Livewire::test(GaleriKelola::class)
            ->set('cari', substr($this->token, 0, 1))
            ->assertSee($foto->judul_foto);

        Livewire::test(GaleriKelola::class)
            ->set('cari', "x'")
            ->assertDontSee($foto->judul_foto);
    }

    public function test_srch1_pilih_semua_hanya_memilih_baris_yang_sesuai_hasil_cari(): void
    {
        $album = $this->buatAlbum('Album Basah ' . $this->token);
        $cocok = $this->buatFoto($album, 'FotoCocok ' . $this->token);
        $lain = $this->buatFoto($album, 'Foto Lain Samesta', 'Keterangan ' . $this->token . 'lain');

        Livewire::test(GaleriKelola::class)
            ->set('cari', $cocok->judul_foto)
            ->set('pilihSemua', true)
            ->assertSet('selectedFoto', [$cocok->id])
            ->assertNotSet('selectedFoto', [$lain->id]);

        Livewire::test(GaleriKelola::class)
            ->set('cari', 'Album Basah ' . $this->token)
            ->set('pilihSemuaAlbum', true)
            ->assertSet('selectedAlbum', [$album->id]);

        Livewire::test(UnduhanKelola::class)
            ->set('cari', 'DokumenPilih ' . $this->token)
            ->set('pilihSemua', true)
            ->assertSet('selectedUnduhan', []);

        $dokumen = $this->buatUnduhan('DokumenPilih ' . $this->token);

        Livewire::test(UnduhanKelola::class)
            ->set('cari', $dokumen->judul_dokumen)
            ->set('pilihSemua', true)
            ->assertSet('selectedUnduhan', [$dokumen->id]);
    }

    // =========================================================================
    // GAL-2 — aksi massal tanpa pilihan harus memberi pesan, bukan diam-diam
    // =========================================================================

    public function test_gal2_bulk_hapus_tanpa_pilihan_muncul_pesan_dan_baris_utuh(): void
    {
        $album = $this->buatAlbum('Album Selamat ' . $this->token);
        $foto = $this->buatFoto($album, 'Foto Selamat ' . $this->token);

        Livewire::test(GaleriKelola::class)
            ->call('bulkDeleteFoto')
            ->assertSee('Pilih minimal satu foto yang akan dihapus.')
            ->assertSet('pilihSemua', false);

        Livewire::test(GaleriKelola::class)
            ->call('bulkDeleteAlbum')
            ->assertSee('Pilih minimal satu album yang akan dihapus.')
            ->assertSet('pilihSemuaAlbum', false);

        $this->assertDatabaseHas('media_galeri_foto', ['id' => $foto->id]);
        $this->assertDatabaseHas('media_galeri_album', ['id' => $album->id]);
    }

    // =========================================================================
    // VAL-1 — MenuKelola: inline edit tervalidasi + pesan Bahasa Indonesia
    // =========================================================================

    public function test_val1_inline_edit_menolak_nilai_kosong_tanpa_mengubah_baris(): void
    {
        $menu = $this->buatMenu('Menu ' . $this->token, ['tautan' => '/qa-tetap']);

        foreach (['nama' => '', 'tautan' => '   '] as $kolom => $nilai) {
            Livewire::test(MenuKelola::class)
                ->call('updateInline', $menu->id, $kolom, $nilai)
                ->assertSee('Perubahan tidak disimpan');
        }

        $menu->refresh();
        $this->assertSame('Menu ' . $this->token, $menu->nama);
        // Sebelum tambal: tautan kosong ikut tersimpan sehingga baris kehilangan link.
        $this->assertSame('/qa-tetap', $menu->tautan);
    }

    public function test_val1_inline_edit_menolak_teks_melebihi_panjang_kolom(): void
    {
        $menu = $this->buatMenu('Menu ' . $this->token);

        // Sebelum tambal: 200 karakter menembus kolom varchar(150) dan berujung
        // SQLSTATE[22001] Data too long (HTTP 500) di MenuKelola.
        Livewire::test(MenuKelola::class)
            ->call('updateInline', $menu->id, 'nama', str_repeat('A', 200))
            ->assertSee('Nama / Label menu maksimal 150 karakter')
            ->assertSee('Perubahan tidak disimpan');

        $this->assertSame('Menu ' . $this->token, $menu->fresh()->nama);
    }

    public function test_val1_inline_edit_menolak_urutan_bukan_angka(): void
    {
        $menu = $this->buatMenu('Menu ' . $this->token, ['urutan' => 7]);

        // Sebelum tambal: nilai non-angka disimpan dan oleh MySQL diubah menjadi 0.
        Livewire::test(MenuKelola::class)
            ->call('updateInline', $menu->id, 'urutan', 'abc')
            ->assertSee('Perubahan tidak disimpan: Urutan harus berupa bilangan bulat.');

        $this->assertSame(7, (int) $menu->fresh()->urutan);

        Livewire::test(MenuKelola::class)
            ->call('updateInline', $menu->id, 'urutan', '-3')
            ->assertSee('Perubahan tidak disimpan: Urutan tidak boleh negatif.');

        $this->assertSame(7, (int) $menu->fresh()->urutan);
    }

    public function test_val1_inline_edit_menyimpan_nilai_yang_sah(): void
    {
        $menu = $this->buatMenu('Menu ' . $this->token, ['tautan' => '/qa-lama']);

        Livewire::test(MenuKelola::class)
            ->call('updateInline', $menu->id, 'nama', 'Nama Baru ' . $this->token)
            ->assertSee('tersimpan');

        $menu->refresh();
        $this->assertSame('Nama Baru ' . $this->token, $menu->nama);

        Livewire::test(MenuKelola::class)
            ->call('updateInline', $menu->id, 'tautan', '/qa-baru')
            ->call('updateInline', $menu->id, 'urutan', '12');

        $menu->refresh();
        $this->assertSame('/qa-baru', $menu->tautan);
        $this->assertSame(12, (int) $menu->urutan);
    }

    public function test_val1_inline_edit_menolak_kolom_di_luar_daftar_yang_diizinkan(): void
    {
        $menu = $this->buatMenu('Menu ' . $this->token);

        Livewire::test(MenuKelola::class)
            ->call('updateInline', $menu->id, 'status_aktif', '0')
            ->assertSee('tidak dapat diubah langsung dari tabel');

        $this->assertTrue((bool) $menu->fresh()->status_aktif);
    }

    public function test_val1_inline_edit_menolak_baris_yang_sudah_hilang(): void
    {
        Livewire::test(MenuKelola::class)
            ->call('updateInline', (string) Str::uuid(), 'nama', 'Menu Hantu')
            ->assertSee('Menu yang ingin diubah tidak ditemukan — mungkin baru saja dihapus.');
    }

    public function test_val1_simpan_modal_invalid_memakai_pesan_bahasa_indonesia(): void
    {
        Livewire::test(MenuKelola::class)
            ->call('bukaModalTambah')
            ->set('nama', '')
            ->set('tautan', '')
            ->call('simpan')
            ->assertHasErrors(['nama' => 'required', 'tautan' => 'required'])
            ->assertSee('Nama / Label menu wajib diisi.')
            ->assertSee('Tautan / URL menu wajib diisi.')
            // Modal tetap terbuka dan nilai yang tadi diketik tidak dibersihkan.
            ->assertSet('showModal', true)
            ->assertSet('nama', '');
    }

    public function test_val1_simpan_modal_menolak_induk_dari_dir_sendiri(): void
    {
        $menu = $this->buatMenu('Induk ' . $this->token);

        Livewire::test(MenuKelola::class)
            ->call('bukaModalEdit', $menu->id)
            ->set('induk_id', $menu->id)
            ->call('simpan')
            ->assertHasErrors(['induk_id'])
            ->assertSee('Menu tidak dapat menjadi induk bagi dirinya sendiri.');

        $this->assertNull($menu->fresh()->induk_id);
    }

    public function test_val1_pencarian_menu_membersihkan_pilihan_massal(): void
    {
        $menu = $this->buatMenu('Cari ' . $this->token);

        Livewire::test(MenuKelola::class)
            ->set('selectAll', true)
            ->assertNotSet('selectedIds', [])
            ->set('pencarian', $this->token)
            ->assertSet('selectedIds', [])
            ->assertSet('selectAll', false)
            ->assertSee($menu->nama);
    }

    public function test_val1_pindah_grup_membersihkan_pilihan_dan_kata_kunci(): void
    {
        Livewire::test(MenuKelola::class)
            ->set('pencarian', 'sesuatu')
            ->set('selectAll', true)
            ->call('setGrup', 'frontend_footer')
            ->assertSet('grup', 'frontend_footer')
            ->assertSet('selectedIds', [])
            ->assertSet('selectAll', false)
            ->assertSet('pencarian', '');
    }

    public function test_val1_pencarian_menu_tidak_terkena_wildcard_dan_tidak_peka_kapital(): void
    {
        $menu = $this->buatMenu('Camouflase ' . Str::upper($this->token));

        Livewire::test(MenuKelola::class)
            ->set('pencarian', '%')
            ->assertDontSee($menu->nama);

        Livewire::test(MenuKelola::class)
            ->set('pencarian', Str::lower($menu->nama))
            ->assertSee($menu->nama);

        Livewire::test(MenuKelola::class)
            ->set('pencarian', 'zzzzzzzzzzzz')
            ->assertDontSee($menu->nama);
    }

    public function test_val1_aksi_massal_menu_tanpa_pilihan_muncul_pesan(): void
    {
        Livewire::test(MenuKelola::class)
            ->call('bulkHapus')
            ->assertSee('Pilih minimal satu menu yang akan dihapus.');

        Livewire::test(MenuKelola::class)
            ->call('bulkToggleStatus', false)
            ->assertSee('Pilih minimal satu menu yang akan dinonaktifkan.');
    }

    // =========================================================================
    // VAL-2 — PengaturanKelola: semua rule teks punya pesan Indonesia
    // =========================================================================

    public function test_val2_simpan_pengaturan_gagal_memakai_pesan_bahasa_indonesia(): void
    {
        Livewire::test(PengaturanKelola::class)
            ->set('nama_situs', '')
            ->call('simpan')
            ->assertHasErrors(['nama_situs' => 'required'])
            ->assertSee('Nama situs wajib diisi.')
            ->assertDontSee('The nama situs field is required')
            ->assertSet('nama_situs', '');
    }

    public function test_val2_simpan_pengaturan_menolak_email_tidak_valid_dengan_pesan_sendiri(): void
    {
        Livewire::test(PengaturanKelola::class)
            ->set('email_kontak', 'bukan-email')
            ->call('simpan')
            ->assertHasErrors(['email_kontak' => 'email'])
            ->assertSee('Format email kontak tidak valid')
            ->assertSet('email_kontak', 'bukan-email');
    }

    public function test_val2_simpan_pengaturan_menolak_teks_terlalu_panjang(): void
    {
        Livewire::test(PengaturanKelola::class)
            ->set('nama_situs', str_repeat('X', 201))
            ->call('simpan')
            ->assertHasErrors(['nama_situs' => 'max'])
            ->assertSee('Nama situs maksimal 200 karakter.');
    }

    // =========================================================================
    // BER-3 — copy flash harus mengikuti status yang benar-benar tersimpan
    // =========================================================================

    public function test_ber3_simpan_draft_pada_artikel_lama_tidak_mengklaim_diterbitkan(): void
    {
        $berita = $this->buatBerita('Berita ' . $this->token, 'published');

        Livewire::test(BeritaKelola::class)
            ->set('beritaId', $berita->id)
            ->set('judul', $berita->judul)
            ->set('slug', $berita->slug)
            ->set('kategori_id', $berita->kategori_id)
            ->set('ringkasan', $berita->ringkasan)
            ->set('isi_konten', $berita->isi_konten)
            ->set('gambar_utama', $berita->gambar_utama)
            ->set('status_publikasi', 'published')
            ->call('simpanDraft')
            ->assertDontSee('berhasil diterbitkan')
            ->assertSee('disimpan sebagai draf');

        $this->assertDatabaseHas('media_berita', ['id' => $berita->id, 'status_publikasi' => 'draft']);
    }

    public function test_ber3_simpan_draft_artikel_baru_menyebut_disimpan_sebagai_draf(): void
    {
        $kategori = $this->buatKategoriBerita();
        $judul = 'Berita Draf ' . $this->token;

        Livewire::test(BeritaKelola::class)
            ->set('judul', $judul)
            ->set('slug', Str::slug($judul))
            ->set('kategori_id', $kategori->id)
            ->set('ringkasan', 'Ringkasan artikel draf ronda lima.')
            ->set('isi_konten', 'Isi konten artikel draf yang panjangnya lebih dari sepuluh karakter.')
            ->set('gambar_utama', 'https://example.test/' . $this->token . '.jpg')
            ->call('simpanDraft')
            ->assertHasNoErrors()
            ->assertSee('disimpan sebagai draf');

        $tersimpan = Berita::where('judul', $judul)->first();
        $this->assertNotNull($tersimpan);
        $this->assertSame('draft', $tersimpan->status_publikasi);
    }

    // =========================================================================
    // Unit: pembantu Pencarian
    // =========================================================================

    public function test_pencarian_menormalkan_term_dan_mengescape_wildcard(): void
    {
        $this->assertNull(Pencarian::polaLike(''));
        $this->assertNull(Pencarian::polaLike('   '));
        $this->assertNull(Pencarian::polaLike(null));
        $this->assertSame('%kormi%', Pencarian::polaLike('  kormi  '));
        $this->assertSame('%100\%%', Pencarian::polaLike('100%'));
        $this->assertSame('%a\_b%', Pencarian::polaLike('a_b'));
        $this->assertSame('%c\\\\d%', Pencarian::polaLike('c\\d'));
        $this->assertNull(Pencarian::polaLike(str_repeat('x', 101)));
        $this->assertSame('%kormi%', Pencarian::polaLower('KORMI'));
    }

    // =========================================================================
    // Fixture
    // =========================================================================

    private function buatAlbum(?string $judul = null, ?string $deskripsi = null): GaleriAlbum
    {
        $judul ??= 'Album ' . $this->token;

        return GaleriAlbum::create([
            'id' => (string) Str::uuid(),
            'judul_album' => $judul,
            'slug' => Str::slug($judul) . '-' . $this->token,
            'tanggal_kegiatan' => now()->toDateString(),
            'deskripsi' => $deskripsi,
            'status_tampil' => true,
        ]);
    }

    private function buatFoto(GaleriAlbum $album, string $judul, ?string $keterangan = null): GaleriFoto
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

    private function buatUnduhan(string $judul): Unduhan
    {
        $kategori = KategoriUnduhan::create([
            'id' => (string) Str::uuid(),
            'nama_kategori' => 'Kat ' . $this->token,
            'slug' => 'kat-' . $this->token,
        ]);

        return Unduhan::create([
            'id' => (string) Str::uuid(),
            'kategori_id' => $kategori->id,
            'pengunggah_id' => $this->penggunaId(),
            'judul_dokumen' => $judul,
            'berkas_path' => 'https://example.test/' . $this->token . '.pdf',
            'ekstensi_berkas' => 'PDF',
            'ukuran_berkas' => '1,2 MB',
            'status_publik' => true,
        ]);
    }

    private function buatMenu(string $nama, array $opsi = []): Menu
    {
        return Menu::create(array_merge([
            'id' => (string) Str::uuid(),
            'grup' => 'frontend_header',
            'nama' => $nama,
            'tautan' => '/qa-' . $this->token,
            'urutan' => 900,
            'status_aktif' => true,
        ], $opsi));
    }

    private function buatKategoriBerita(): KategoriBerita
    {
        // Tidak di-cache antar-test: DatabaseTransactions menggulung baris ini pada test
        // berikutnya, sehingga kategori lama tidak akan lolos rule exists:.
        return KategoriBerita::create([
            'id' => (string) Str::uuid(),
            'nama_kategori' => 'Kategori ' . $this->token,
            'slug' => 'kategori-' . $this->token,
        ]);
    }

    private function buatBerita(string $judul, string $status): Berita
    {
        return Berita::create([
            'id' => (string) Str::uuid(),
            'kategori_id' => $this->buatKategoriBerita()->id,
            'penulis_id' => $this->penggunaId(),
            'judul' => $judul,
            'slug' => Str::slug($judul),
            'ringkasan' => 'Ringkasan berita uji ronda lima.',
            'isi_konten' => 'Isi konten berita uji yang panjangnya lebih dari sepuluh karakter.',
            'gambar_utama' => 'https://example.test/' . $this->token . '.jpg',
            'status_publikasi' => $status,
            'status_unggulan' => false,
        ]);
    }

    /**
     * Id pengguna yang sudah ada — hanya dibaca, tidak dibuat/diubah, supaya baseline
     * sys_pengguna tidak bergeser karena test ini.
     */
    private function penggunaId(): string
    {
        $id = Pengguna::query()->value('id');

        $this->assertNotNull($id, 'sys_pengguna kosong — test ini butuh satu baris pengguna untuk penulis/pengunggah.');

        return (string) $id;
    }
}
