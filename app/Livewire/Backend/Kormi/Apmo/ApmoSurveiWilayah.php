<?php

namespace App\Livewire\Backend\Kormi\Apmo;

use App\Livewire\Frontend\Kormi\Tentang\DutaOlahragaDaftar;
use App\Models\Kormi\DutaOlahraga;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use App\Services\RekapSurveiApmoWilayah;
use App\Services\StorageService;
use App\Support\KolomLaporanApmo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.layouts.admin')]
#[Title('Monitoring Survei APMO per Wilayah - KORMI CMS')]
class ApmoSurveiWilayah extends Component
{
    use WithFileUploads;
    #[Url(as: 'tab')]
    public string $tab = 'kecamatan';

    #[Url(as: 'urut')]
    public string $urut = 'nama';

    #[Url(as: 'arah')]
    public string $arah = 'asc';

    /**
     * Kata kunci pencarian. Ikut URL (seperti tab/urut/arah) supaya reload atau tautan yang
     * dibagikan tetap menyaring sama, dan isi berkas ekspor selalu sama dengan layar.
     */
    #[Url(as: 'cari')]
    public string $cari = '';

    /**
     * Saringan status rekap duta pada tab "duta": semua, tanpa, atau ganda.
     *
     * Dipisah dari $tab supaya tautan "lihat desa tanpa duta" dapat dibagikan tanpa kehilangan
     * kata pencarian. Nilai asing dikembalikan ke "semua" di mount().
     */
    #[Url(as: 'duta')]
    public string $statusDuta = 'semua';

    /**
     * Kecamatan yang blok rincian desanya dibuka.
     *
     * Hanya id string yang ikut snapshot Livewire (pola PartisipasiKelola: model di properti
     * publik ikut disintesis dan findOrFail saat hidrasi, sehingga baris master yang dihapus di
     * tab lain membuat seluruh tombol halaman mati dengan 404). Id yang tidak lagi ada di
     * data master dianggap tidak ada, jadi halaman tetap terisi tanpa error.
     */
    #[Url(as: 'kecamatan')]
    public ?string $kecamatanTerpilih = null;

    /**
     * Desa/kelurahan yang daftar isian surveinya dibuka. Pada tab "kecamatan" desa ini harus
     * anak dari $kecamatanTerpilih; pada tab "desa" ia berdiri sendiri.
     */
    #[Url(as: 'desa')]
    public ?string $desaTerpilih = null;

    /**
     * Berapa baris isian yang sudah dimuat pada satu blok daftar isian. Tidak ikut URL:
     * ini volume tampilan, bukan wilayah yang sedang dibaca. Dikunci supaya klien tidak bisa
     * menaikkannya lewat payload Livewire dan memaksa query besar.
     */
    #[Locked]
    public int $batasIsian = RekapSurveiApmoWilayah::BATAS_ISIAN;

    public function mount(): void
    {
        // Kata kunci dari URL dipangkas ke batas yang sama dengan validasi ekspor, sehingga
        // tautan panjang tidak membebani query maupun membuat layar != berkas.
        $this->cari = mb_substr(trim($this->cari), 0, 100);

        if (! in_array($this->tab, ['kecamatan', 'desa', 'duta'], true)) {
            $this->tab = 'kecamatan';
        }

        if (! in_array($this->statusDuta, ['semua', 'tanpa', 'ganda'], true)) {
            $this->statusDuta = 'semua';
        }

        if (! in_array($this->urut, ['nama', 'total'], true)) {
            $this->urut = 'nama';
        }

        if (! in_array($this->arah, ['asc', 'desc'], true)) {
            $this->arah = 'asc';
        }

        $this->batasIsian = max(1, $this->batasIsian);
    }

    public function pilihTab(string $tab): void
    {
        if (! in_array($tab, ['kecamatan', 'desa', 'duta'], true)) {
            return;
        }

        $this->tab = $tab;

        // Kecamatan induk tidak berlaku lagi di tab desa (dan sebaliknya), jadi rantai
        // rinciannya ditutup supaya tidak ada blok anak yang tertinggal dari tab sebelumnya.
        $this->kecamatanTerpilih = null;
        $this->desaTerpilih = null;
        $this->statusDuta = 'semua';
        $this->batasIsian = RekapSurveiApmoWilayah::BATAS_ISIAN;

        // Modal profil hanya milik tab Rekap Duta; pindah tab tanpa menutupnya akan
        // meninggalkan form duta di atas tabel yang sedang tidak relevan.
        $this->resetFormProfil();
    }

    /**
     * Saring baris rekap duta tanpa memuat ulang seluruh halaman.
     */
    public function pilihStatusDuta(string $status): void
    {
        if (! in_array($status, ['semua', 'tanpa', 'ganda'], true)) {
            return;
        }

        $this->statusDuta = $status;
    }

    public function urutkan(string $kolom): void
    {
        if (! in_array($kolom, ['nama', 'total'], true)) {
            return;
        }

        if ($this->urut === $kolom) {
            $this->arah = $this->arah === 'asc' ? 'desc' : 'asc';
        } else {
            $this->urut = $kolom;
            $this->arah = $kolom === 'total' ? 'desc' : 'asc';
        }
    }

    /**
     * Buka/tutup daftar desa milik satu kecamatan. Kecamatan lain yang sedang terbuka ditutup
     * (accordion: satu induk per waktu), sehingga satu layar tidak pernah menaruh puluhan blok
     * anak sekaligus.
     */
    public function bukaKecamatan(string $id): void
    {
        if ($this->kecamatanTerpilih === $id) {
            $this->kecamatanTerpilih = null;
            $this->desaTerpilih = null;
            $this->batasIsian = RekapSurveiApmoWilayah::BATAS_ISIAN;

            return;
        }

        $this->kecamatanTerpilih = $id;
        $this->desaTerpilih = null;
        $this->batasIsian = RekapSurveiApmoWilayah::BATAS_ISIAN;
    }

    /**
     * Buka/tutup daftar isian satu desa/kelurahan.
     *
     * Di tab kecamatan, desa dari kecamatan lain tidak boleh membuka bloknya: itu akan
     * menampilkan isian desa bernama sama di kecamatan berbeda.
     */
    public function bukaDesa(string $id): void
    {
        if ($this->desaTerpilih === $id) {
            $this->desaTerpilih = null;
            $this->batasIsian = RekapSurveiApmoWilayah::BATAS_ISIAN;

            return;
        }

        $this->desaTerpilih = $id;
        $this->batasIsian = RekapSurveiApmoWilayah::BATAS_ISIAN;
    }

    /** Tambah 50 baris isian pada blok yang sedang terbuka. */
    public function muatIsianBerikut(): void
    {
        $this->batasIsian += RekapSurveiApmoWilayah::BATAS_ISIAN;
    }

    // ==========================================
    // ISIAN LANGSUNG TAB REKAP DUTA
    // ==========================================

    /**
     * Kolom duta yang boleh diubah langsung dari tab Rekap Duta.
     *
     * Hanya tiga kolom pembayaran/identitas ini: telepon, email, dan alamat duta tetap hanya
     * ada di halaman Duta, supaya tab wilayah tidak menjadi salinan formulir duta.
     */
    private const BIDANG_SUNTING = ['nama_lengkap', 'nama_bank', 'nomor_rekening'];

    /**
     * Simpan satu kolom satu duta dari sel tabel. Ditulis sebagai method terpisah, bukan lewat
     * DutaKelola, karena halaman ini menyaring dan mengurut barisnya sendiri.
     *
     * Gagal validasi dibalas flash 'error' dan TIDAK dilempar sebagai ValidationException:
     * komponen x-table.editable-cell menutup selnya begitu panggilan selesai, sedangkan
     * exception membuat Livewire menolak panggilan sehingga sel membeku berisi teks yang ditolak.
     *
     * Setelah simpan, render() membaca ulang rekapnya (service dibuat per permintaan, jadi
     * simpanan petaDutaRinci tidak dipakai dari sebelum edit), sehingga baris ikut pindah ke
     * posisi abjad baru dan angka "Jumlah Duta" tetap benar.
     */
    public function updateFieldInline(string $id, string $field, mixed $value): void
    {
        $this->pastikanSuperAdmin();

        if (! in_array($field, self::BIDANG_SUNTING, true)) {
            $this->tolak('Kolom duta tersebut tidak bisa diubah dari halaman ini.');

            return;
        }

        $duta = DutaOlahraga::find($id);

        if (! $duta) {
            $this->tolak('Data duta itu tidak ditemukan. Muat ulang halaman lalu pilih ulang.');

            return;
        }

        $nilai = is_scalar($value) ? trim((string) $value) : '';

        // Nilai yang sama persis dengan yang tersimpan bukan perubahan: dihentikan sebelum validasi
        // supaya duta dengan bank lama di luar daftar (hasil import) tidak tertolak saat
        // pilihannya hanya dibuka ulang tanpa diganti.
        if ($nilai === trim((string) $duta->{$field})) {
            return;
        }

        $tersimpan = $this->suntingKolomDuta($duta, $field, $nilai);

        if ($tersimpan === false) {
            return;
        }

        $duta->save();

        session()->flash('pesan', $this->pesanSukses($field, $duta->nama_lengkap));
    }

    /**
     * Validasikan dan tempel satu nilai ke model; false bila ditolak (pesan sudah diflash).
     */
    private function suntingKolomDuta(DutaOlahraga $duta, string $field, string $nilai): bool
    {
        $aturan = match ($field) {
            'nama_lengkap' => ['required', 'min:3', 'max:150'],
            'nama_bank' => ['nullable', Rule::in(DutaOlahragaDaftar::DAFTAR_BANK)],
            default => ['nullable', 'digits_between:6,25'],
        };

        $validator = Validator::make(
            [$field => $nilai === '' ? null : $nilai],
            [$field => $aturan],
            [
                'nama_lengkap.required' => 'Nama duta wajib diisi.',
                'nama_lengkap.min' => 'Nama duta minimal 3 karakter.',
                'nama_lengkap.max' => 'Nama duta maksimal 150 karakter.',
                'nama_bank.in' => 'Bank yang dipilih tidak ada dalam daftar bank.',
                'nomor_rekening.digits_between' => 'Nomor rekening harus berupa angka 6-25 digit.',
            ]
        );

        if ($validator->fails()) {
            $this->tolak($validator->errors()->first($field));

            return false;
        }

        // Kolom ini boleh kosong di database: nilai kosong ditulis null supaya rekap dan berkas
        // Excel menampilkan sel kosong, bukan string kosong yang dianggap terisi.
        $duta->{$field} = $nilai === '' ? null : $nilai;

        return true;
    }

    private function pesanSukses(string $field, string $namaDuta): string
    {
        $kolom = match ($field) {
            'nama_lengkap' => 'nama duta',
            'nama_bank' => 'nama bank',
            default => 'nomor rekening',
        };

        return 'Berhasil mengubah '.$kolom.' untuk '.$namaDuta.'.';
    }

    private function tolak(string $pesan): void
    {
        session()->flash('error', $pesan);
    }

    private function pastikanSuperAdmin(): void
    {
        // Aksi Livewire dikirim ke /livewire/update, bukan ke rute halaman, jadi middleware
        // `peran:super-admin` pada /admin/apmo/wilayah tidak menjagai method tulis di sini.
        abort_unless(auth()->check() && auth()->user()->isSuperAdmin(), 403);
    }

    // ==========================================
    // MODAL EDIT PROFIL DUTA (TAB REKAP DUTA)
    // ==========================================

    /**
     * Batas tahun yang masih masuk akal untuk duta aktif: 2020 (tahun program dimulai) sampai
     * satu windu ke depan supaya rencana pemilihan tidak tertolak.
     */
    private const TAHUN_MIN = 2020;

    private const TAHUN_MAX = 2034;

    public bool $tampilkanModalProfil = false;

    /** Duta yang sedang disunting; null bila modal tertutup. */
    public ?string $profilId = null;

    public string $nama_lengkap = '';

    public string $jenis_kelamin = 'L';

    public string $tempat_lahir = '';

    public ?string $tanggal_lahir = null;

    public string $pendidikan_terakhir = '';

    public string $pekerjaan_profesi = '';

    public string $kecamatan_id = '';

    public string $desa_kelurahan_id = '';

    public string $alamat_domisili = '';

    public string $nomor_telepon = '';

    public string $email = '';

    public string $akun_instagram = '';

    public string $kategori_duta = '';

    public int $tahun_pemilihan = 2026;

    public string $gelar_prestasi = '';

    public string $deskripsi_prestasi = '';

    public string $nama_bank = '';

    public string $nomor_rekening = '';

    /** Path MinIO foto yang sudah tersimpan (bukan file yang sedang diunggah). */
    public string $foto_url = '';

    /** File sementara dari x-form.image-upload; null berarti foto tidak diganti. */
    public mixed $uploadFotoDuta = null;

    /**
     * Isi modal dengan satu duta. Guard tetap dipasang: aksi ini memuat data pribadi duta
     * (telepon, email, rekening, foto) ke dalam snapshot yang dikirim ke peramban.
     */
    public function bukaFormProfil(string $id): void
    {
        $this->pastikanSuperAdmin();

        $duta = DutaOlahraga::find($id);

        if (! $duta) {
            $this->tolak('Data duta itu tidak ditemukan. Muat ulang halaman lalu pilih ulang.');

            return;
        }

        $this->isiFormProfil($duta);
        $this->tampilkanModalProfil = true;
        $this->resetErrorBag();
    }

    public function tutupFormProfil(): void
    {
        $this->resetFormProfil();
    }

    /**
     * Ganti kecamatan menutup pilihan desa: desa dari kecamatan lain tidak lagi valid,
     * dan menyimpannya akan memindahkan duta ke desa yang bukan anak kecamatan terpilih.
     */
    public function updatedKecamatanId(): void
    {
        $this->desa_kelurahan_id = '';
    }

    /**
     * Simpan seluruh profil duta dari modal. Bendera status (aktif, unggulan, status
     * pendaftaran) sengaja tidak ikut ditulis: itu wilayah halaman /admin/duta.
     */
    public function simpanProfil(): void
    {
        $this->pastikanSuperAdmin();

        $duta = $this->profilId ? DutaOlahraga::find($this->profilId) : null;

        if (! $duta) {
            $this->resetFormProfil();
            $this->tolak('Data duta itu tidak ditemukan. Muat ulang halaman lalu pilih ulang.');

            return;
        }

        // Validasi gagal => ValidationException => Livewire memuat ulang modal dengan pesan
        // merah di bawah tiap kolom dan TIDAK menyimpan apa pun. Berbeda dengan isian langsung,
        // di sini exception justru yang diharapkan: form tetap terbuka.
        $this->validate($this->aturanProfil($duta), $this->pesanProfil());

        $foto = $this->foto_url;

        if ($this->uploadFotoDuta) {
            $pathBaru = $this->unggahFotoProfil();

            if ($pathBaru === null) {
                return;
            }

            // Berkas lama baru dihapus setelah yang pasti tersimpan: unggahan yang ditolak
            // server tidak boleh menghapus foto yang sedang tampil.
            if ($foto !== '' && $foto !== $pathBaru) {
                app(StorageService::class)->hapusFile($foto);
            }

            $foto = $pathBaru;
        }

        $nama = trim($this->nama_lengkap);

        $duta->update($this->dataProfil($foto));

        $this->resetFormProfil();
        session()->flash('pesan', 'Profil duta '.$nama.' berhasil diperbarui.');
    }

    /**
     * Aturan main satu kolom satu nilai, sama ketatnya dengan DutaKelola kecuali pada bendera
     * status. Nilai yang sudah tersimpan di baris ini selalu diterima supaya data hasil import
     * (bank atau desa di luar daftar kini) dapat disimpan ulang tanpa diubah.
     *
     * @return array<string, mixed>
     */
    private function aturanProfil(DutaOlahraga $duta): array
    {
        // Desa lama ditoleransi hanya bila kecamatan tidak diganti: kalau induknya diganti,
        // desa warisan itu memang harus ikut berpindah, bukan lolos sebagai "tidak berubah".
        $wilayahTetap = (string) $duta->kecamatan_id === $this->kecamatan_id;
        $desaLama = $wilayahTetap ? (string) ($duta->desa_kelurahan_id ?? '') : '';

        return [
            'nama_lengkap' => 'required|min:3|max:150',
            'jenis_kelamin' => 'required|in:L,P',
            'tempat_lahir' => 'nullable|max:100',
            'tanggal_lahir' => 'nullable|date',
            'pendidikan_terakhir' => 'nullable|max:50',
            'pekerjaan_profesi' => 'nullable|max:100',
            'kecamatan_id' => 'required|exists:ref_kecamatan,id',
            'desa_kelurahan_id' => [
                'nullable',
                Rule::exists('ref_desa_kelurahan', 'id')->where(
                    fn ($query) => $query->where('kecamatan_id', $this->kecamatan_id)
                        ->when($desaLama !== '', fn ($sub) => $sub->orWhere('id', $desaLama))
                ),
            ],
            'alamat_domisili' => 'nullable|min:10|max:500',
            'nomor_telepon' => 'nullable|max:25',
            'email' => 'nullable|email|max:100',
            'akun_instagram' => 'nullable|max:100',
            'kategori_duta' => 'required|max:100',
            'tahun_pemilihan' => 'required|integer|min:'.self::TAHUN_MIN.'|max:'.self::TAHUN_MAX,
            'gelar_prestasi' => 'nullable|max:150',
            'deskripsi_prestasi' => 'nullable|max:1500',
            'nama_bank' => ['nullable', Rule::in($this->daftarTermasukLama(DutaOlahragaDaftar::DAFTAR_BANK, $duta->nama_bank))],
            'nomor_rekening' => 'nullable|digits_between:6,25',
            // Sama persis dengan aturan unggah foto di halaman Duta: berkas ditolak sebelum
            // sempat naik ke MinIO, pesannya tampil di kolom foto dan modal tetap terbuka.
            'uploadFotoDuta' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ];
    }

    /** @return array<string, string> */
    private function pesanProfil(): array
    {
        return [
            'nama_lengkap.required' => 'Nama duta wajib diisi.',
            'nama_lengkap.min' => 'Nama duta minimal 3 karakter.',
            'nama_lengkap.max' => 'Nama duta maksimal 150 karakter.',
            'jenis_kelamin.required' => 'Jenis kelamin wajib dipilih.',
            'tempat_lahir.max' => 'Tempat lahir maksimal 100 karakter.',
            'tanggal_lahir.date' => 'Tanggal lahir harus berupa tanggal yang valid.',
            'pendidikan_terakhir.max' => 'Pendidikan terakhir maksimal 50 karakter.',
            'pekerjaan_profesi.max' => 'Pekerjaan maksimal 100 karakter.',
            'kecamatan_id.required' => 'Kecamatan penugasan wajib dipilih.',
            'kecamatan_id.exists' => 'Kecamatan tersebut tidak ada di data master.',
            'desa_kelurahan_id.exists' => 'Desa/kelurahan tersebut bukan bagian kecamatan yang dipilih.',
            'alamat_domisili.min' => 'Alamat minimal 10 karakter.',
            'alamat_domisili.max' => 'Alamat maksimal 500 karakter.',
            'nomor_telepon.max' => 'Nomor telepon maksimal 25 karakter.',
            'email.email' => 'Format email tidak valid.',
            'email.max' => 'Email maksimal 100 karakter.',
            'akun_instagram.max' => 'Username Instagram maksimal 100 karakter.',
            'kategori_duta.required' => 'Kategori duta wajib diisi.',
            'kategori_duta.max' => 'Kategori duta maksimal 100 karakter.',
            'tahun_pemilihan.required' => 'Tahun pemilihan wajib diisi.',
            'tahun_pemilihan.integer' => 'Tahun pemilihan harus berupa angka.',
            'tahun_pemilihan.min' => 'Tahun pemilihan tidak boleh sebelum '.self::TAHUN_MIN.'.',
            'tahun_pemilihan.max' => 'Tahun pemilihan tidak boleh setelah '.self::TAHUN_MAX.'.',
            'gelar_prestasi.max' => 'Gelar prestasi maksimal 150 karakter.',
            'deskripsi_prestasi.max' => 'Deskripsi prestasi maksimal 1500 karakter.',
            'nama_bank.in' => 'Bank yang dipilih tidak ada dalam daftar bank.',
            'nomor_rekening.digits_between' => 'Nomor rekening harus berupa angka 6-25 digit.',
            'uploadFotoDuta.image' => 'Berkas foto harus berupa gambar.',
            'uploadFotoDuta.mimes' => 'Format foto harus JPG, JPEG, PNG, atau WEBP.',
            'uploadFotoDuta.max' => 'Ukuran foto maksimal 5 MB.',
        ];
    }

    /**
     * Peta kolom untuk model. Nilai kosong ditulis null agar rekap dan berkas Excel
     * menampilkan sel kosong, bukan string kosong yang dianggap terisi.
     *
     * @return array<string, mixed>
     */
    private function dataProfil(string $foto): array
    {
        return [
            'kecamatan_id' => $this->kecamatan_id,
            'desa_kelurahan_id' => $this->desa_kelurahan_id ?: null,
            'nama_lengkap' => trim($this->nama_lengkap),
            'jenis_kelamin' => $this->jenis_kelamin,
            'tempat_lahir' => trim($this->tempat_lahir) ?: null,
            'tanggal_lahir' => $this->tanggal_lahir ?: null,
            'pendidikan_terakhir' => trim($this->pendidikan_terakhir) ?: null,
            'pekerjaan_profesi' => trim($this->pekerjaan_profesi) ?: null,
            'alamat_domisili' => trim($this->alamat_domisili) ?: null,
            'nomor_telepon' => trim($this->nomor_telepon) ?: null,
            'email' => trim($this->email) ?: null,
            // "@user" dari tempel-salin profil Instagram disimpan sebagai "user".
            'akun_instagram' => trim(str_replace('@', '', $this->akun_instagram)) ?: null,
            'kategori_duta' => trim($this->kategori_duta),
            'tahun_pemilihan' => (int) $this->tahun_pemilihan,
            'gelar_prestasi' => trim($this->gelar_prestasi) ?: null,
            'deskripsi_prestasi' => trim($this->deskripsi_prestasi) ?: null,
            'nama_bank' => $this->nama_bank ?: null,
            // Tetap string: nomor berawal nol tidak boleh terpotong seperti angka.
            'nomor_rekening' => trim($this->nomor_rekening) ?: null,
            'foto_url' => $foto ?: null,
        ];
    }

    /**
     * Unggah foto ke disk; null bila ditolak (pesan error sudah menempel di kolom foto).
     */
    private function unggahFotoProfil(): ?string
    {
        try {
            return app(StorageService::class)->uploadGambar($this->uploadFotoDuta, 'duta');
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            report($e);
            $this->addError('uploadFotoDuta', $e->getMessage());

            return null;
        }
    }

    private function isiFormProfil(DutaOlahraga $duta): void
    {
        $this->profilId = $duta->id;
        $this->nama_lengkap = (string) $duta->nama_lengkap;
        $this->jenis_kelamin = $duta->jenis_kelamin === 'P' ? 'P' : 'L';
        $this->tempat_lahir = (string) ($duta->tempat_lahir ?? '');
        $this->tanggal_lahir = $duta->tanggal_lahir ? $duta->tanggal_lahir->format('Y-m-d') : null;
        $this->pendidikan_terakhir = (string) ($duta->pendidikan_terakhir ?? '');
        $this->pekerjaan_profesi = (string) ($duta->pekerjaan_profesi ?? '');
        $this->kecamatan_id = (string) ($duta->kecamatan_id ?? '');
        $this->desa_kelurahan_id = (string) ($duta->desa_kelurahan_id ?? '');
        $this->alamat_domisili = (string) ($duta->alamat_domisili ?? '');
        $this->nomor_telepon = (string) ($duta->nomor_telepon ?? '');
        $this->email = (string) ($duta->email ?? '');
        $this->akun_instagram = (string) ($duta->akun_instagram ?? '');
        // Kolom ini NOT NULL di database dan <select>-nya tidak punya pilihan kosong, jadi
        // baris lama tanpa kategori dibuka dengan pilihan pertama, bukan nilai kosong.
        $this->kategori_duta = (string) ($duta->kategori_duta ?: DutaOlahragaDaftar::KATEGORI_DUTA[0]);
        $this->tahun_pemilihan = (int) ($duta->tahun_pemilihan ?: $this->tahunPemilihanAwal());
        $this->gelar_prestasi = (string) ($duta->gelar_prestasi ?? '');
        $this->deskripsi_prestasi = (string) ($duta->deskripsi_prestasi ?? '');
        $this->nama_bank = (string) ($duta->nama_bank ?? '');
        $this->nomor_rekening = (string) ($duta->nomor_rekening ?? '');
        $this->foto_url = (string) ($duta->foto_url ?? '');
        $this->uploadFotoDuta = null;
    }

    private function resetFormProfil(): void
    {
        $this->tampilkanModalProfil = false;
        $this->profilId = null;
        $this->uploadFotoDuta = null;

        // Data pribadi tidak ditinggalkan di snapshot saat modal sudah tertutup.
        $this->reset(
            'nama_lengkap', 'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir', 'pendidikan_terakhir',
            'pekerjaan_profesi', 'kecamatan_id', 'desa_kelurahan_id', 'alamat_domisili', 'nomor_telepon',
            'email', 'akun_instagram', 'kategori_duta', 'gelar_prestasi', 'deskripsi_prestasi',
            'nama_bank', 'nomor_rekening', 'foto_url'
        );

        $this->tahun_pemilihan = $this->tahunPemilihanAwal();
    }

    private function tahunPemilihanAwal(): int
    {
        return min(self::TAHUN_MAX, max(self::TAHUN_MIN, (int) now()->year));
    }

    /**
     * Daftar pilihan `<select>` yang tetap memuat nilai lama di luar daftar.
     *
     * @param  list<string>  $daftar
     * @return list<string>
     */
    private function daftarTermasukLama(array $daftar, ?string $lama): array
    {
        $lama = trim((string) $lama);

        if ($lama !== '' && ! in_array($lama, $daftar, true)) {
            array_unshift($daftar, $lama);
        }

        return $daftar;
    }

    /**
     * Data isi modal: daftar opsi `<select>` dan nama untuk judul. Hanya diambil saat modal
     * terbuka — halaman rekap tidak pernah membayar query master tambahan.
     *
     * @return array<string, mixed>
     */
    private function dataModalProfil(): array
    {
        if (! $this->tampilkanModalProfil) {
            return [];
        }

        $duta = $this->profilId ? DutaOlahraga::find($this->profilId) : null;

        // Desa yang sedang terpilih selalu ikut diambil walau sudah bukan anak kecamatan
        // terpilih (data lama/pindah manual): <select> tidak boleh kehilangan nilainya.
        $desa = DesaKelurahan::query()
            ->where('kecamatan_id', $this->kecamatan_id)
            ->orWhere('id', $this->desa_kelurahan_id)
            ->orderBy('nama_desa_kelurahan')
            ->get(['id', 'nama_desa_kelurahan', 'kecamatan_id']);

        return [
            'profilNama' => (string) ($duta->nama_lengkap ?? $this->nama_lengkap),
            'kecamatanModal' => Kecamatan::orderBy('nama_kecamatan')->get(['id', 'nama_kecamatan']),
            'desaModal' => $desa,
            'desaModalInduk' => (string) $this->kecamatan_id,
            'kategoriModal' => $this->daftarTermasukLama(DutaOlahragaDaftar::KATEGORI_DUTA, $duta->kategori_duta ?? $this->kategori_duta),
            'pendidikanModal' => $this->daftarTermasukLama(DutaOlahragaDaftar::PENDIDIKAN_TERAKHIR, $duta->pendidikan_terakhir ?? $this->pendidikan_terakhir),
            'bankModal' => $this->daftarTermasukLama(DutaOlahragaDaftar::DAFTAR_BANK, $duta->nama_bank ?? $this->nama_bank),
        ];
    }

    /**
     * Tautan ekspor .xlsx. Sengaja lewat anchor + route GET (bukan aksi Livewire): respons
     * Livewire dikodekan base64 di dalam payload JSON, sehingga berkas besar menumpuk di
     * memori browser dan server sekaligus.
     *
     * Urutan dan kata kunci yang dipakai saat ini ikut dikirim supaya isi berkas sama dengan
     * yang sedang dibaca di layar.
     */
    public function urlEkspor(string $level, ?string $kecamatanId = null, ?string $desaId = null): string
    {
        $param = ['level' => $level, 'urut' => $this->urut, 'arah' => $this->arah];

        if (trim($this->cari) !== '') {
            $param['cari'] = $this->cari;
        }

        // Hanya kirim parameter yang benar-benar dipakai level itu. Level kecamatan selalu
        // memuat seluruh kecamatan, jadi `kecamatan` akan divalidasi lalu diabaikan di
        // controller — lebih baik tidak dikirim sejak awal. `desa` hanya bermakna untuk isian.
        if ($kecamatanId && in_array($level, ['desa', 'isian'], true)) {
            $param['kecamatan'] = $kecamatanId;
        }

        if ($desaId && $level === 'isian') {
            $param['desa'] = $desaId;
        }

        // Saringan "tanpa/ganda" ikut dikirim supaya berkas berisi baris yang sama dengan layar.
        // Namanya `status_duta`, bukan `duta`, karena `duta` di halaman ini adalah nama tab.
        if ($level === 'duta' && $this->statusDuta !== 'semua') {
            $param['status_duta'] = $this->statusDuta;
        }

        return route('admin.apmo.wilayah.export', $param);
    }

    public function render(RekapSurveiApmoWilayah $rekap)
    {
        $data = $rekap->rekap();

        if ($this->tab === 'duta') {
            // Tab rekap duta tidak membuka rincian isian: semua baris berasal dari master desa
            // dan peta duta yang sama dengan tab desa, lalu disaring status dan kata kunci.
            $desa = $rekap->desaRekapDuta($data['desa'], $this->statusDuta, $this->cari, $this->urut, $this->arah);

            return view('livewire.backend.kormi.apmo.apmo-survei-wilayah', [
                // Tetap per desa: kartu KPI, chip saringan, dan warna baris dihitung dari sini.
                'baris' => $desa,
                // Tabel dan berkas ekspor digambar per duta supaya bank/rekening tidak digabung
                // dalam satu sel saat satu desa punya lebih dari satu duta.
                'barisDuta' => KolomLaporanApmo::barisDuta($desa, $rekap->petaDutaRinci()),
                'ringkasan' => $data['ringkasan'],
                'kecamatanAktif' => null,
                'desaBuka' => [],
                'desaAktif' => null,
                'isian' => ['total' => 0, 'baris' => []],
                'kolomIsian' => KolomLaporanApmo::kolomIsian(),
                'urlEksporRekap' => $this->urlEkspor('duta'),
                'urlEksporDesa' => null,
                ...$this->dataModalProfil(),
            ]);
        }

        $semua = $this->tab === 'kecamatan' ? $data['kecamatan'] : $data['desa'];

        $baris = $rekap->saringDanUrut($semua, $this->cari, $this->urut, $this->arah);

        // Kecamatan yang sedang dibuka dicari dari SELURUH rekap, bukan dari $baris: kata
        // pencarian bisa membuat induknya tidak tampil, tetapi blok anak yang dibuka lewat URL
        // tetap harus bisa dibaca. Id asing menghasilkan null, jadi halaman tidak pernah error.
        $kecamatanAktif = $this->tab === 'kecamatan' && $this->kecamatanTerpilih
            ? collect($data['kecamatan'])->firstWhere('id', $this->kecamatanTerpilih)
            : null;

        $desaBuka = $kecamatanAktif
            // Tautan ekspor dibuat di php: "$this" pada view yang dipanggil lewat @include tidak
            // terjamin menunjuk komponen, jadi tiap baris desa membawa url_isian-nya sendiri.
            ? $this->tempelUrlIsian($rekap->desaPerKecamatan($data['desa'], $kecamatanAktif['id'], $this->urut, $this->arah))
            : [];

        // Di tab desa rinciannya dibuka langsung dari baris desa, tanpa induk kecamatan.
        $desaAktif = $this->cariDesaAktif($this->tab === 'kecamatan' ? $desaBuka : $data['desa']);

        if ($this->tab === 'desa') {
            $baris = $this->tempelUrlIsian($baris);
        }

        return view('livewire.backend.kormi.apmo.apmo-survei-wilayah', [
            'baris' => $baris,
            'ringkasan' => $data['ringkasan'],
            'kecamatanAktif' => $kecamatanAktif,
            'desaBuka' => $desaBuka,
            'desaAktif' => $desaAktif,
            'isian' => $desaAktif
                ? $rekap->daftarIsian($rekap->wilayahDariDesa($desaAktif), $this->batasIsian)
                : ['total' => 0, 'baris' => []],
            'kolomIsian' => KolomLaporanApmo::kolomIsian(),
            'urlEksporRekap' => $this->urlEkspor($this->tab),
            'urlEksporDesa' => $kecamatanAktif ? $this->urlEkspor('desa', $kecamatanAktif['id']) : null,
        ]);
    }

    /**
     * Pasang tautan ekspor daftar isian pada tiap baris rekap desa.
     *
     * @param  list<array<string, mixed>>  $desa
     * @return list<array<string, mixed>>
     */
    private function tempelUrlIsian(array $desa): array
    {
        foreach ($desa as $indeks => $baris) {
            $desa[$indeks]['url_isian'] = $this->urlEkspor(
                'isian',
                $baris['kecamatan_id'] ?? null,
                $baris['id'] ?? null
            );
        }

        return $desa;
    }

    /**
     * Desa yang rinciannya dibuka, divalidasi terhadap daftar tempat ia seharusnya berada.
     * Id asing (master dihapus, tautan lama) menghasilkan null: blok anak sekadar tidak muncul,
     * tanpa exception dan tanpa query tambahan.
     *
     * @param  list<array<string, mixed>>  $daftarDesa
     * @return array<string, mixed>|null
     */
    private function cariDesaAktif(array $daftarDesa): ?array
    {
        if (! $this->desaTerpilih) {
            return null;
        }

        return collect($daftarDesa)->firstWhere('id', $this->desaTerpilih);
    }
}
