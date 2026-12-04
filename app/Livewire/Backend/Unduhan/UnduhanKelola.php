<?php

namespace App\Livewire\Backend\Unduhan;

use App\Models\Content\KategoriUnduhan;
use App\Models\Core\Pengguna;
use App\Models\Content\Unduhan;
use App\Services\StorageService;
use App\Support\Pencarian;
use App\Support\PenolakanUnggahanStaging;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

#[Layout('components.layouts.admin')]
#[Title('Kelola Unduhan & Regulasi - KORMI CMS')]
class UnduhanKelola extends Component
{
    use WithPagination, WithFileUploads;

    public string $mode = 'tabel'; // 'tabel' atau 'form'
    public string $tampilanMode = 'tabel'; // 'tabel' atau 'grid'
    public string $cari = '';
    public string $kategoriDipilih = 'Semua';
    public string $statusDipilih = 'Semua';
    public string $sortField = 'dibuat_pada';
    public string $sortDirection = 'desc';
    public int $perPage = 10;

    // Bulk selection
    public array $selectedUnduhan = [];
    public bool $pilihSemua = false;

    // Backward compatibility for automated tests
    public bool $tampilkanModal = false;

    // Form fields
    public ?string $unduhanId = null;
    public string $judul_dokumen = '';
    public string $kategori_id = '';
    public string $berkas_path = '';       // path di MinIO
    public string $ekstensi_berkas = 'PDF';
    public string $ukuran_berkas = '';
    public string $deskripsi_singkat = '';
    public bool $status_publik = true;

    // File upload sementara
    public $uploadBerkas = null;

    protected function rules(): array
    {
        $rules = [
            'judul_dokumen'  => 'required|min:3|max:255',
            'kategori_id'    => 'required|exists:media_kategori_unduhan,id',
            'ekstensi_berkas'=> 'required|max:10',
        ];

        // RAR dan PPT lama sengaja tidak didukung: libmagic tidak dapat membedakannya
        // secara andal sehingga upload semacam ini selalu berujung kegagalan. Untuk RAR,
        // StorageService membalas dengan pesan Indonesia yang menyebut solusi ZIP.
        $rules['uploadBerkas'] = 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,pptx,zip|max:51200';

        return $rules;
    }

    /**
     * Pesan validasi. Sengaja method, bukan property: Livewire membaca messages() lebih
     * dulu (HandlesValidation::providedOrGlobalRulesMessagesAndAttributes) sehingga pesan
     * "format ditolak" bisa menyebut ekstensi yang benar-benar diunggah. Sebelumnya kalimat
     * ini keras mengomel soal RAR untuk semua kegagalan, jadi unggahan .ppt disalahkan
     * sebagai .rar.
     */
    protected function messages(): array
    {
        return [
            'judul_dokumen.required'  => 'Judul dokumen wajib diisi.',
            'kategori_id.required'    => 'Kategori wajib dipilih.',
            'uploadBerkas.required'   => 'File dokumen wajib diunggah untuk data baru.',
            'uploadBerkas.file'       => 'Harus berupa file.',
            'uploadBerkas.mimes'      => $this->pesanFormatDokumen(),
            'uploadBerkas.max'        => 'Ukuran file maksimal 50 MB.',
        ];
    }

    /**
     * Kalimat penolakan memakai nama berkas yang sedang dipilih pengguna.
     *
     * F-8 (Ronde 6): bila ekstensi berkas justru TERMASUK daftar yang diizinkan (mis. .doc)
     * tetapi validator mimes: gagal membaca isinya, kalimat StorageService "Format .doc tidak
     * didukung. Yang diperbolehkan: ... DOC ..." terdengar kontradiktif — DOC jelas disebut
     * boleh. Untuk kasus itu pesan diganti menjadi "format tidak dapat dikenali", tanpa
     * mengubah daftar mimes: maupun logika StorageService.
     */
    protected function pesanFormatDokumen(): string
    {
        $ekstensi = $this->uploadBerkas
            ? (string) $this->uploadBerkas->getClientOriginalExtension()
            : '';

        if ($ekstensi !== '' && in_array(strtolower($ekstensi), $this->ekstensiDiizinkan(), true)) {
            $nama = (string) $this->uploadBerkas->getClientOriginalName();

            return 'Isi berkas "' . $nama . '" tidak dikenali sebagai dokumen .' . strtolower($ekstensi)
                . ' yang sah, jadi formatnya tidak bisa diverifikasi. Buka berkas di aplikasi aslinya lalu'
                . ' simpan/ekspor ulang (disarankan .docx, .xlsx, .pptx atau .pdf), kemudian unggah kembali.';
        }

        return app(StorageService::class)->pesanDokumenDitolak('', $ekstensi);
    }

    /**
     * Daftar ekstensi yang diterima aturan mimes: di rules(), dibaca dari aturan itu sendiri
     * supaya pesan penolakan tidak pernah menyebut daftar yang berbeda dari yang divalidasi.
     *
     * @return array<int, string>
     */
    protected function ekstensiDiizinkan(): array
    {
        $aturan = $this->rules()['uploadBerkas'] ?? '';

        $mimes = Str::afterLast((string) $aturan, 'mimes:');
        $mimes = Str::before($mimes, '|');

        return array_values(array_filter(array_map('trim', explode(',', strtolower($mimes)))));
    }

    /**
     * Alasan penolakan langkah staging (berkas > 50 MB) dalam bahasa Indonesia.
     *
     * Method ini sengaja menimpa WithFileUploads::_uploadErrored: tanpa override, pesan yang
     * muncul di blok @error('uploadBerkas') adalah kalimat validator bahasa Inggris yang
     * menyebut nama properti ("The uploadBerkas field must not be greater than 51200
     * kilobytes."). Kuncinya tetap nama properti, jadi pesan masih terlihat di formulir.
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        $this->addError($name, PenolakanUnggahanStaging::pesan($errorsInJson));
    }

    public function mount(): void
    {
        $firstKat = KategoriUnduhan::first();
        if ($firstKat) {
            $this->kategori_id = $firstKat->id;
        }
    }

    public function updatedCari(): void           { $this->resetPage(); }
    public function updatedKategoriDipilih(): void { $this->resetPage(); }
    public function updatedStatusDipilih(): void   { $this->resetPage(); }
    public function updatedPerPage(): void         { $this->resetPage(); }

    public function sortBy(string $field): void
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }
        $this->resetPage();
    }

    public function updatedPilihSemua(bool $value): void
    {
        if ($value) {
            $pola = Pencarian::polaLike($this->cari);
            $query = Unduhan::query()
                ->when($this->kategoriDipilih !== 'Semua', fn($q) => $q->where('kategori_id', $this->kategoriDipilih))
                ->when($this->statusDipilih !== 'Semua', fn($q) => $q->where('status_publik', $this->statusDipilih === 'publik'))
                ->when($pola, fn($q, $p) => $q->where('judul_dokumen', 'like', $p));
            $this->selectedUnduhan = $query->pluck('id')->map(fn($id) => (string) $id)->toArray();
        } else {
            $this->selectedUnduhan = [];
        }
    }

    public function resetSelection(): void
    {
        $this->selectedUnduhan = [];
        $this->pilihSemua = false;
    }

    public function bulkPublish(): void
    {
        if (empty($this->selectedUnduhan)) return;
        Unduhan::whereIn('id', $this->selectedUnduhan)->update(['status_publik' => true]);
        $count = count($this->selectedUnduhan);
        $this->resetSelection();
        session()->flash('pesan', "{$count} dokumen berhasil diubah menjadi Publik!");
    }

    public function bulkPrivate(): void
    {
        if (empty($this->selectedUnduhan)) return;
        Unduhan::whereIn('id', $this->selectedUnduhan)->update(['status_publik' => false]);
        $count = count($this->selectedUnduhan);
        $this->resetSelection();
        session()->flash('pesan', "{$count} dokumen berhasil diubah menjadi Privat!");
    }

    public function bulkDelete(): void
    {
        if (empty($this->selectedUnduhan)) return;
        $count = count($this->selectedUnduhan);
        $dokumens = Unduhan::whereIn('id', $this->selectedUnduhan)->get();
        $storage = app(StorageService::class);

        // RONDE 8 butir 5 (M-8): DELETE baris dulu, berkas sesudah (lihat hapus()).
        foreach ($dokumens as $u) {
            $u->delete();
        }

        foreach ($dokumens as $u) {
            $storage->hapusFile($u->berkas_path);
        }

        $this->resetSelection();
        session()->flash('pesan', "{$count} dokumen berhasil dihapus secara permanen!");
    }

    public function setFilterKategori(string $kategoriId): void
    {
        $this->kategoriDipilih = $kategoriId;
        $this->resetPage();
    }

    public function setFilterStatus(string $status): void
    {
        $this->statusDipilih = $status;
        $this->resetPage();
    }

    public function resetSemuaFilter(): void
    {
        $this->cari = '';
        $this->kategoriDipilih = 'Semua';
        $this->statusDipilih = 'Semua';
        $this->sortField = 'dibuat_pada';
        $this->sortDirection = 'desc';
        $this->resetPage();
    }

    /**
     * Update ekstensi dan ukuran otomatis saat file dipilih.
     *
     * Ekstensi dibaca dari ISI berkas (lewat StorageService), bukan dari nama file klien,
     * supaya badge "Format" sama dengan ekstensi kunci object yang nanti ditulis ke bucket.
     */
    public function updatedUploadBerkas(): void
    {
        if ($this->uploadBerkas) {
            $storage = app(StorageService::class);
            $this->ekstensi_berkas = $storage->ekstensiDariFile($this->uploadBerkas);
            $this->ukuran_berkas   = $storage->getUkuranBerkas($this->uploadBerkas);
        }
    }

    public function kembaliKeTabel(): void
    {
        $this->mode = 'tabel';
        $this->tampilkanModal = false;
        $this->resetForm();
    }

    public function bukaFormTambah(): void
    {
        $this->resetForm();
        $firstKat = KategoriUnduhan::first();
        if ($firstKat) {
            $this->kategori_id = $firstKat->id;
        }
        $this->mode = 'form';
        $this->tampilkanModal = true;
        $this->resetErrorBag();
    }

    public function bukaModalTambah(): void { $this->bukaFormTambah(); }

    public function bukaFormEdit(string $id): void
    {
        $u = Unduhan::findOrFail($id);
        $this->unduhanId       = $u->id;
        $this->judul_dokumen   = $u->judul_dokumen;
        $this->kategori_id     = $u->kategori_id;
        $this->berkas_path     = $u->berkas_path ?? '';
        $this->ekstensi_berkas = $u->ekstensi_berkas;
        $this->ukuran_berkas   = $u->ukuran_berkas;
        $this->status_publik   = (bool) $u->status_publik;
        $this->uploadBerkas    = null;
        $this->mode = 'form';
        $this->tampilkanModal = true;
        $this->resetErrorBag();
    }

    public function bukaModalEdit(string $id): void { $this->bukaFormEdit($id); }

    public function simpan(): void
    {
        $this->validate();

        /** @var StorageService $storage */
        $storage = app(StorageService::class);

        $pengunggahId = auth()->id() ?? Pengguna::first()?->id ?? Unduhan::first()?->pengunggah_id;

        $pathBerkas     = $this->berkas_path;
        $ekstensi       = $this->ekstensi_berkas;
        $ukuran         = $this->ukuran_berkas;

        if ($this->uploadBerkas) {
            // Upload lebih dulu; berkas lama baru dihapus setelah yang pasti tersimpan.
            try {
                $pathBaru = $storage->uploadBerkas($this->uploadBerkas, 'unduhan');
            } catch (\InvalidArgumentException $e) {
                $this->addError('uploadBerkas', $e->getMessage());

                return;
            } catch (\RuntimeException $e) {
                report($e);
                $this->addError('uploadBerkas', $e->getMessage());

                return;
            }

            if (!empty($this->berkas_path) && $this->berkas_path !== $pathBaru) {
                $storage->hapusFile($this->berkas_path);
            }

            $pathBerkas = $pathBaru;
            $ekstensi   = strtoupper(pathinfo($pathBaru, PATHINFO_EXTENSION));
            $ukuran     = $storage->getUkuranBerkas($this->uploadBerkas);
        }

        $data = [
            'judul_dokumen'   => $this->judul_dokumen,
            'kategori_id'     => $this->kategori_id,
            'berkas_path'     => $pathBerkas,
            'ekstensi_berkas' => strtoupper($ekstensi),
            'ukuran_berkas'   => $ukuran,
            'status_publik'   => $this->status_publik,
            'pengunggah_id'   => $pengunggahId,
        ];

        if ($this->unduhanId) {
            Unduhan::findOrFail($this->unduhanId)->update($data);
            session()->flash('pesan', 'Dokumen unduhan berhasil diperbarui!');
        } else {
            $data['id']              = (string) Str::uuid();
            $data['jumlah_unduhan']  = 0;
            Unduhan::create($data);
            session()->flash('pesan', 'Dokumen baru berhasil ditambahkan ke repositori unduhan!');
        }

        $this->kembaliKeTabel();
    }

    public function hapus(string $id): void
    {
        $u     = Unduhan::findOrFail($id);
        $judul = $u->judul_dokumen;
        $berkas = $u->berkas_path;

        // RONDE 8 butir 5 (M-8): baris dihapus lebih dulu, berkas dibersihkan setelah state
        // basis data pasti — bila DELETE gagal (mis. RESTRICT dari relasi), tautan unduhan
        // masih berfungsi alih-alih mengarah ke objek yang sudah tidak ada.
        $u->delete();
        app(StorageService::class)->hapusFile($berkas);

        session()->flash('pesan', 'Dokumen "' . Str::limit($judul, 35) . '" berhasil dihapus.');
    }

    public function toggleStatusPublik(string $id): void
    {
        $u = Unduhan::findOrFail($id);
        $u->update(['status_publik' => !$u->status_publik]);
        session()->flash('pesan', 'Status publikasi dokumen diperbarui.');
    }

    public function resetForm(): void
    {
        $this->unduhanId       = null;
        $this->judul_dokumen   = '';
        $this->kategori_id     = '';
        $this->berkas_path     = '';
        $this->ekstensi_berkas = 'PDF';
        $this->ukuran_berkas   = '';
        $this->deskripsi_singkat = '';
        $this->status_publik   = true;
        $this->uploadBerkas    = null;
    }

    public function render()
    {
        $kategoriList = KategoriUnduhan::withCount('unduhan')->orderBy('nama_kategori')->get();
        $polaCari = Pencarian::polaLike($this->cari);

        $query = Unduhan::with('kategori', 'pengunggah')
            ->when($this->kategoriDipilih !== 'Semua', fn($q) => $q->where('kategori_id', $this->kategoriDipilih))
            ->when($this->statusDipilih !== 'Semua', fn($q) => $q->where('status_publik', $this->statusDipilih === 'publik'))
            ->when($polaCari, fn($q, $p) => $q->where('judul_dokumen', 'like', $p))
            ->orderBy($this->sortField, $this->sortDirection);

        return view('livewire.backend.unduhan.unduhan-kelola', [
            'kategoriList'  => $kategoriList,
            'unduhanList'   => $query->paginate($this->perPage),
            'totalDokumen'  => Unduhan::count(),
            'totalPublik'   => Unduhan::where('status_publik', true)->count(),
            'totalPrivat'   => Unduhan::where('status_publik', false)->count(),
            'totalHits'     => Unduhan::sum('jumlah_unduhan'),
        ]);
    }
}
