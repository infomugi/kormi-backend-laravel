<?php

namespace App\Livewire\Backend\Galeri;

use App\Models\Content\GaleriAlbum;
use App\Models\Content\GaleriFoto;
use App\Services\StorageService;
use App\Support\Pencarian;
use App\Support\Slug;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

#[Layout('components.layouts.admin')]
#[Title('Kelola Galeri & Album - KORMI CMS')]
class GaleriKelola extends Component
{
    use WithPagination, WithFileUploads;

    public string $mode = 'tabel'; // 'tabel', 'form_foto', 'form_album'
    public string $tabAktif = 'foto'; // 'foto' atau 'album'
    public string $tampilanMode = 'grid'; // 'grid' atau 'tabel'
    public string $cari = '';
    public string $albumDipilih = 'Semua';
    public string $sortField = 'urutan';
    public string $sortDirection = 'asc';
    public int $perPage = 12;

    // Album sort & filter
    public string $albumSortField = 'tanggal_kegiatan';
    public string $albumSortDirection = 'desc';
    public string $albumStatusFilter = 'semua'; // 'semua', 'publik', 'draft'

    // Bulk selection Foto
    public array $selectedFoto = [];
    public bool $pilihSemua = false;

    // Bulk selection Album
    public array $selectedAlbum = [];
    public bool $pilihSemuaAlbum = false;

    // Form Foto Tunggal
    public bool $tampilkanModalFoto = false;
    public ?string $editFotoId = null;
    public string $album_id = '';
    public string $judul_foto = '';
    public string $gambar_url = ''; // path MinIO
    public string $deskripsi_foto = '';
    public string $tipe_grid = 'normal';
    public int $urutan_foto = 1;
    public $uploadFoto = null; // file upload sementara

    // Form Upload Bulk Foto ke Album
    public string $bulk_album_id = '';
    public array $uploadBulkFoto = []; // array of UploadedFile
    public string $bulk_judul_prefix = '';
    public string $bulk_deskripsi = '';

    // Form Album
    public bool $tampilkanModalAlbum = false;
    public ?string $editAlbumId = null;
    public string $judul_album = '';
    public string $deskripsi_album = '';
    public string $gambar_sampul = ''; // path MinIO
    public string $tanggal_kegiatan = '';
    public string $lokasi = '';
    public bool $status_tampil = true;
    public $uploadSampul = null; // file upload sementara
    public array $uploadAlbumBulkFoto = []; // upload foto sekaligus saat buat/edit album

    protected function rulesFoto(): array
    {
        $rules = [
            'album_id'   => 'required|exists:media_galeri_album,id',
            'judul_foto' => 'required|min:3|max:150',
            'tipe_grid'  => 'required|in:normal,col-span-2,col-span-2 row-span-2,col-span-1 row-span-2,col-span-2 row-span-1',
            'urutan_foto'=> 'required|integer',
        ];

        $rules['uploadFoto'] = 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240';

        return $rules;
    }

    protected function rulesBulkFoto(): array
    {
        return [
            'bulk_album_id'      => 'required|exists:media_galeri_album,id',
            'uploadBulkFoto'     => 'required|array|min:1',
            'uploadBulkFoto.*'   => 'image|mimes:jpg,jpeg,png,webp|max:10240',
            'bulk_judul_prefix'  => 'nullable|max:100',
        ];
    }

    protected function rulesAlbum(): array
    {
        $rules = [
            'judul_album'     => 'required|min:3|max:150',
            'tanggal_kegiatan'=> 'nullable|date',
        ];

        $rules['uploadSampul'] = 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240';
        $rules['uploadAlbumBulkFoto.*'] = 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240';

        return $rules;
    }

    protected $messages = [
        'album_id.required'      => 'Album wajib dipilih.',
        'judul_foto.required'    => 'Judul foto wajib diisi.',
        'uploadFoto.required'    => 'File foto wajib diunggah.',
        'uploadFoto.image'       => 'File harus berupa gambar.',
        'uploadFoto.mimes'       => 'Format gambar harus jpg, jpeg, png, atau webp.',
        'uploadFoto.max'         => 'Ukuran gambar maksimal 10 MB.',
        'bulk_album_id.required' => 'Album tujuan wajib dipilih.',
        'uploadBulkFoto.required'=> 'Pilih minimal 1 file foto untuk diunggah.',
        'uploadBulkFoto.min'     => 'Pilih minimal 1 file foto.',
        'uploadBulkFoto.*.image' => 'Setiap berkas harus berupa gambar.',
        'uploadBulkFoto.*.mimes' => 'Format gambar harus jpg, jpeg, png, atau webp.',
        'uploadBulkFoto.*.max'   => 'Ukuran setiap foto maksimal 10 MB.',
        'uploadAlbumBulkFoto.*.image' => 'File foto harus berupa gambar.',
        'uploadAlbumBulkFoto.*.mimes' => 'Format gambar harus jpg, jpeg, png, atau webp.',
        'uploadAlbumBulkFoto.*.max'   => 'Ukuran setiap foto maksimal 10 MB.',
        'judul_album.required'   => 'Judul album wajib diisi.',
        'uploadSampul.required'  => 'Sampul album wajib diunggah.',
        'uploadSampul.image'     => 'Sampul harus berupa gambar.',
        'uploadSampul.mimes'     => 'Format sampul harus jpg, jpeg, png, atau webp.',
        'uploadSampul.max'       => 'Ukuran sampul maksimal 10 MB.',
    ];

    public function mount(): void
    {
        $firstAlbum = GaleriAlbum::first();
        if ($firstAlbum) {
            $this->album_id = $firstAlbum->id;
        }
        $this->tanggal_kegiatan = date('Y-m-d');
    }

    public function updatedCari(): void               { $this->resetPage(); }
    public function updatedAlbumDipilih(): void        { $this->resetPage(); }
    public function updatedTabAktif(): void            { $this->resetPage(); $this->resetSelection(); }
    public function updatedPerPage(): void             { $this->resetPage(); }
    public function updatedAlbumSortField(): void      { $this->resetPage(); }
    public function updatedAlbumSortDirection(): void  { $this->resetPage(); }
    public function updatedAlbumStatusFilter(): void   { $this->resetPage(); }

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

    public function sortAlbumBy(string $field): void
    {
        if ($this->albumSortField === $field) {
            $this->albumSortDirection = $this->albumSortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->albumSortField = $field;
            $this->albumSortDirection = 'asc';
        }
        $this->resetPage();
    }

    public function updatedPilihSemua(bool $value): void
    {
        if ($value) {
            $pola = Pencarian::polaLike($this->cari);
            $query = GaleriFoto::query()
                ->when($this->albumDipilih !== 'Semua', fn($q) => $q->where('album_id', $this->albumDipilih))
                ->when($pola, fn($q, $p) => $q->where(fn($sub) => $sub->where('judul_foto', 'like', $p)->orWhere('keterangan_foto', 'like', $p)));
            $this->selectedFoto = $query->pluck('id')->map(fn($id) => (string) $id)->toArray();
        } else {
            $this->selectedFoto = [];
        }
    }

    public function updatedPilihSemuaAlbum(bool $value): void
    {
        if ($value) {
            $pola = Pencarian::polaLike($this->cari);
            $query = GaleriAlbum::query()
                ->when($this->albumStatusFilter === 'publik', fn($q) => $q->where('status_tampil', true))
                ->when($this->albumStatusFilter === 'draft', fn($q) => $q->where('status_tampil', false))
                ->when($pola, fn($q, $p) => $q->where(fn($sub) => $sub->where('judul_album', 'like', $p)->orWhere('deskripsi', 'like', $p)));
            $this->selectedAlbum = $query->pluck('id')->map(fn($id) => (string) $id)->toArray();
        } else {
            $this->selectedAlbum = [];
        }
    }

    public function resetSelection(): void
    {
        $this->selectedFoto = [];
        $this->pilihSemua = false;
        $this->selectedAlbum = [];
        $this->pilihSemuaAlbum = false;
    }

    public function bulkDeleteFoto(): void
    {
        if (empty($this->selectedFoto)) {
            $this->pilihSemua = false;
            session()->flash('pesan', 'Pilih minimal satu foto yang akan dihapus.');

            return;
        }

        $count = count($this->selectedFoto);
        $fotos = GaleriFoto::whereIn('id', $this->selectedFoto)->get();
        $storage = app(StorageService::class);

        // RONDE 8 butir 5 (M-8): state basis data lebih dulu, objek belakangan. Selama
        // hapusFile() jalan sebelum delete, kegagalan DELETE menyisakan baris yang gambalnya
        // sudah hilang (tombol 404 di halaman depan).
        foreach ($fotos as $foto) {
            $foto->delete();
        }

        foreach ($fotos as $foto) {
            $storage->hapusFile($foto->gambar_url);
        }

        $this->resetSelection();
        session()->flash('pesan', "{$count} foto berhasil dihapus dari galeri!");
    }

    public function bulkDeleteAlbum(): void
    {
        if (empty($this->selectedAlbum)) {
            $this->pilihSemuaAlbum = false;
            session()->flash('pesan', 'Pilih minimal satu album yang akan dihapus.');

            return;
        }

        $count = count($this->selectedAlbum);
        $albums = GaleriAlbum::with('foto')->whereIn('id', $this->selectedAlbum)->get();
        $storage = app(StorageService::class);

        foreach ($albums as $album) {
            // Kunci objek dikumpulkan sebelum barisnya hilang; album_id punya ON DELETE CASCADE
            // sehingga foto ikutan terhapus di basis data, jadi objeknya baru dibersihkan
            // setelah DELETE sukses (RONDE 8 butir 5).
            $kunci = [$album->gambar_sampul];
            foreach ($album->foto as $foto) {
                $kunci[] = $foto->gambar_url;
            }

            $album->delete();

            foreach (array_filter($kunci) as $path) {
                $storage->hapusFile($path);
            }
        }

        $this->resetSelection();
        session()->flash('pesan', "{$count} album beserta fotonya berhasil dihapus!");
    }

    public function toggleStatusAlbum(string $id): void
    {
        $album = GaleriAlbum::findOrFail($id);
        $album->status_tampil = !$album->status_tampil;
        $album->save();

        session()->flash('pesan', 'Status album "' . Str::limit($album->judul_album, 30) . '" berhasil diubah menjadi ' . ($album->status_tampil ? 'Publik' : 'Disembunyikan') . '!');
    }

    public function setFilterAlbum(string $albumId): void
    {
        $this->albumDipilih = $albumId;
        $this->resetPage();
    }

    public function resetSemuaFilter(): void
    {
        $this->cari = '';
        $this->albumDipilih = 'Semua';
        $this->sortField = 'urutan';
        $this->sortDirection = 'asc';
        $this->albumSortField = 'tanggal_kegiatan';
        $this->albumSortDirection = 'desc';
        $this->albumStatusFilter = 'semua';
        $this->resetPage();
    }

    // ==========================================
    // BULK UPLOAD FOTO ACTIONS
    // ==========================================
    public function bukaFormBulkFoto(?string $albumId = null): void
    {
        $this->resetBulkFoto();
        if ($albumId && $albumId !== 'Semua') {
            $this->bulk_album_id = $albumId;
        } else {
            $firstAlbum = GaleriAlbum::first();
            if ($firstAlbum) {
                $this->bulk_album_id = $firstAlbum->id;
            }
        }
        $this->mode = 'form_bulk_foto';
        $this->resetErrorBag();
    }

    public function simpanBulkFoto(): void
    {
        $this->validate($this->rulesBulkFoto());

        $album = GaleriAlbum::findOrFail($this->bulk_album_id);

        $hasil = $this->unggahBulkFoto(
            $this->uploadBulkFoto,
            $this->bulk_album_id,
            $this->bulk_judul_prefix,
            $this->bulk_deskripsi
        );

        if ($hasil['berhasil'] === 0) {
            // Tidak ada yang tersimpan: tetap di form agar pengguna bisa mengganti berkas.
            $this->addError('uploadBulkFoto', 'Tidak ada foto yang berhasil diunggah. ' . implode(' ', $hasil['gagal']));

            return;
        }

        $this->setFilterAlbum($this->bulk_album_id);
        $this->tabAktif = 'foto';
        session()->flash('pesan', $this->pesanBulkFoto($hasil, $album->judul_album));
        $this->kembaliKeTabel();
    }

    /**
     * Unggah banyak foto ke satu album tanpa meninggalkan data setengah jadi.
     *
     * Setiap berkas diunggah satu per satu: berkas yang ditolak StorageService dicatat
     * pesannya dan dilewati (bukan 500). Sisa berkas yang sudah masuk bucket baru ditulis
     * ke database dalam SATU transaksi, jadi row dan object selalu ada bersamaan. Bila
     * transaksi gagal, seluruh object yang barusan ditulis dihapus lagi sehingga bucket
     * tidak menampung file yatim.
     *
     * @param  array<int, \Livewire\Features\SupportFileUploads\TemporaryFile>  $files
     * @return array{berhasil:int, total:int, gagal:string[]}
     */
    private function unggahBulkFoto(array $files, string $albumId, string $prefix = '', ?string $deskripsi = null): array
    {
        /** @var StorageService $storage */
        $storage = app(StorageService::class);
        $maxUrutan = (int) GaleriFoto::where('album_id', $albumId)->max('urutan');

        $siap = [];
        $pathBaru = [];
        $gagal = [];

        foreach ($files as $index => $file) {
            $namaAsli = (string) pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $label = Str::limit($namaAsli !== '' ? $namaAsli : 'berkas ' . ($index + 1), 40, '');

            try {
                $pathGambar = $storage->uploadGambar($file, 'galeri/foto');
            } catch (\InvalidArgumentException $e) {
                $gagal[] = "{$label}: {$e->getMessage()}";

                continue;
            } catch (\RuntimeException $e) {
                report($e);
                $gagal[] = "{$label}: {$e->getMessage()}";

                continue;
            }

            $pathBaru[] = $pathGambar;
            $siap[] = [
                'path'   => $pathGambar,
                // Format judul: jika user memasukkan prefix judul, tambahkan nomor
                // (contoh: Dokumentasi FORKAB 01). Jika kosong, pakai nama file asli.
                'judul'  => trim($prefix) !== ''
                    ? trim($prefix) . ' ' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)
                    : Str::headline(str_replace(['_', '-'], ' ', $namaAsli)),
                'urutan' => $maxUrutan + $index + 1,
            ];
        }

        if ($siap === []) {
            return ['berhasil' => 0, 'total' => count($files), 'gagal' => $gagal];
        }

        try {
            DB::transaction(function () use ($siap, $albumId, $deskripsi) {
                foreach ($siap as $foto) {
                    GaleriFoto::create([
                        'id'              => (string) Str::uuid(),
                        'album_id'        => $albumId,
                        'judul_foto'      => $foto['judul'],
                        'gambar_url'      => $foto['path'],
                        'keterangan_foto' => $deskripsi,
                        'tipe_grid'       => 'normal',
                        'urutan'          => $foto['urutan'],
                    ]);
                }
            });
        } catch (\Throwable $e) {
            report($e);

            foreach ($pathBaru as $path) {
                $storage->hapusFile($path);
            }

            $gagal[] = 'Foto sudah terunggah tetapi gagal disimpan ke database, jadi semuanya dibatalkan. Silakan coba lagi.';

            return ['berhasil' => 0, 'total' => count($files), 'gagal' => $gagal];
        }

        return ['berhasil' => count($siap), 'total' => count($siap) + count($gagal), 'gagal' => $gagal];
    }

    /**
     * Pesan laporan hasil bulk upload: seluruh sukses diringkas, sebagian gagal disebut
     * per berkas ("2 dari 5 berhasil, 3 ditolak: ...").
     */
    private function pesanBulkFoto(array $hasil, string $judulAlbum): string
    {
        if ($hasil['gagal'] === []) {
            return "Berhasil mengunggah {$hasil['berhasil']} foto ke album \"{$judulAlbum}\"!";
        }

        return "{$hasil['berhasil']} dari {$hasil['total']} foto berhasil diunggah ke album \"{$judulAlbum}\", "
            . count($hasil['gagal']) . " ditolak: " . implode('; ', $hasil['gagal']);
    }

    public function resetBulkFoto(): void
    {
        $this->bulk_album_id     = '';
        $this->uploadBulkFoto    = [];
        $this->bulk_judul_prefix = '';
        $this->bulk_deskripsi    = '';
    }

    public function hapusFileBulkUpload(int $index): void
    {
        if (isset($this->uploadBulkFoto[$index])) {
            unset($this->uploadBulkFoto[$index]);
            $this->uploadBulkFoto = array_values($this->uploadBulkFoto);
        }
    }

    public function hapusFileAlbumBulkUpload(int $index): void
    {
        if (isset($this->uploadAlbumBulkFoto[$index])) {
            unset($this->uploadAlbumBulkFoto[$index]);
            $this->uploadAlbumBulkFoto = array_values($this->uploadAlbumBulkFoto);
        }
    }

    public function kembaliKeTabel(): void
    {
        $this->mode = 'tabel';
        $this->tampilkanModalFoto  = false;
        $this->tampilkanModalAlbum = false;
        $this->resetFoto();
        $this->resetBulkFoto();
        $this->resetAlbum();
    }

    // ==========================================
    // FOTO ACTIONS
    // ==========================================
    public function bukaFormTambahFoto(): void
    {
        $this->resetFoto();
        $firstAlbum = GaleriAlbum::first();
        if ($firstAlbum) {
            $this->album_id = $firstAlbum->id;
        }
        $this->mode = 'form_foto';
        $this->tampilkanModalFoto = true;
        $this->resetErrorBag();
    }

    public function bukaModalTambahFoto(): void { $this->bukaFormTambahFoto(); }

    public function bukaFormEditFoto(string $id): void
    {
        $foto = GaleriFoto::findOrFail($id);
        $this->editFotoId   = $foto->id;
        $this->album_id     = $foto->album_id;
        $this->judul_foto   = $foto->judul_foto;
        $this->gambar_url   = $foto->gambar_url;
        $this->deskripsi_foto = $foto->keterangan_foto ?? '';
        $this->tipe_grid    = $foto->tipe_grid ?? 'normal';
        $this->urutan_foto  = (int) $foto->urutan;
        $this->uploadFoto   = null;
        $this->mode = 'form_foto';
        $this->tampilkanModalFoto = true;
        $this->resetErrorBag();
    }

    public function bukaModalEditFoto(string $id): void { $this->bukaFormEditFoto($id); }

    public function simpanFoto(): void
    {
        $this->validate($this->rulesFoto());

        /** @var StorageService $storage */
        $storage = app(StorageService::class);

        $pathGambar = $this->gambar_url;
        if ($this->uploadFoto) {
            // Unggah lebih dulu; berkas lama baru dihapus setelah yang baru pasti
            // tersimpan, supaya unggahan yang ditolak tidak menghapus berkas aktif.
            try {
                $pathBaru = $storage->uploadGambar($this->uploadFoto, 'galeri/foto');
            } catch (\InvalidArgumentException $e) {
                $this->addError('uploadFoto', $e->getMessage());

                return;
            } catch (\RuntimeException $e) {
                report($e);
                $this->addError('uploadFoto', $e->getMessage());

                return;
            }

            if (!empty($this->gambar_url) && $this->gambar_url !== $pathBaru) {
                $storage->hapusFile($this->gambar_url);
            }

            $pathGambar = $pathBaru;
        }

        if ($this->editFotoId) {
            $foto = GaleriFoto::findOrFail($this->editFotoId);
            $foto->update([
                'album_id'        => $this->album_id,
                'judul_foto'      => $this->judul_foto,
                'gambar_url'      => $pathGambar,
                'keterangan_foto' => $this->deskripsi_foto,
                'tipe_grid'       => $this->tipe_grid,
                'urutan'          => $this->urutan_foto,
            ]);
            session()->flash('pesan', 'Foto galeri berhasil diperbarui!');
        } else {
            GaleriFoto::create([
                'id'              => (string) Str::uuid(),
                'album_id'        => $this->album_id,
                'judul_foto'      => $this->judul_foto,
                'gambar_url'      => $pathGambar,
                'keterangan_foto' => $this->deskripsi_foto,
                'tipe_grid'       => $this->tipe_grid,
                'urutan'          => $this->urutan_foto,
            ]);
            session()->flash('pesan', 'Foto baru berhasil ditambahkan ke album!');
        }

        $this->kembaliKeTabel();
    }

    public function hapusFoto(string $id): void
    {
        $foto  = GaleriFoto::findOrFail($id);
        $judul = $foto->judul_foto;
        $path  = $foto->gambar_url;

        // RONDE 8 butir 5 (M-8): delete baris dulu, baru bersihkan objeknya.
        $foto->delete();
        app(StorageService::class)->hapusFile($path);

        session()->flash('pesan', 'Foto "' . Str::limit($judul, 35) . '" berhasil dihapus dari galeri.');
    }

    public function resetFoto(): void
    {
        $this->editFotoId   = null;
        $this->judul_foto   = '';
        $this->gambar_url   = '';
        $this->deskripsi_foto = '';
        $this->tipe_grid    = 'normal';
        $this->urutan_foto  = 1;
        $this->uploadFoto   = null;
    }

    // ==========================================
    // ALBUM ACTIONS
    // ==========================================
    public function bukaFormTambahAlbum(): void
    {
        $this->resetAlbum();
        $this->mode = 'form_album';
        $this->tampilkanModalAlbum = true;
        $this->resetErrorBag();
    }

    public function bukaModalTambahAlbum(): void { $this->bukaFormTambahAlbum(); }

    public function bukaFormEditAlbum(string $id): void
    {
        $album = GaleriAlbum::findOrFail($id);
        $this->editAlbumId    = $album->id;
        $this->judul_album    = $album->judul_album;
        $this->deskripsi_album= $album->deskripsi ?? '';
        $this->gambar_sampul  = $album->gambar_sampul ?? '';
        $this->tanggal_kegiatan = $album->tanggal_kegiatan ? $album->tanggal_kegiatan->format('Y-m-d') : date('Y-m-d');
        $this->lokasi         = $album->lokasi ?? '';
        $this->status_tampil  = (bool) $album->status_tampil;
        $this->uploadSampul   = null;
        $this->mode = 'form_album';
        $this->tampilkanModalAlbum = true;
        $this->resetErrorBag();
    }

    public function bukaModalEditAlbum(string $id): void { $this->bukaFormEditAlbum($id); }

    public function simpanAlbum(): void
    {
        $this->validate($this->rulesAlbum());

        /** @var StorageService $storage */
        $storage = app(StorageService::class);

        $pathSampul = $this->gambar_sampul;
        if ($this->uploadSampul) {
            // Unggah lebih dulu; berkas lama baru dihapus setelah yang baru pasti
            // tersimpan, supaya unggahan yang ditolak tidak menghapus berkas aktif.
            try {
                $pathBaru = $storage->uploadGambar($this->uploadSampul, 'galeri/album');
            } catch (\InvalidArgumentException $e) {
                $this->addError('uploadSampul', $e->getMessage());

                return;
            } catch (\RuntimeException $e) {
                report($e);
                $this->addError('uploadSampul', $e->getMessage());

                return;
            }

            if (!empty($this->gambar_sampul) && $this->gambar_sampul !== $pathBaru) {
                $storage->hapusFile($this->gambar_sampul);
            }

            $pathSampul = $pathBaru;
        }

        // RONDE 8 butir 8: media_galeri_album.slug berindex UNIQUE. Dua album dengan judul sama
        // (mis. "Diklat 2026" dibuat dua kali) dulu berujung SQLSTATE[23000] = HTTP 500 tanpa
        // pesan. Slug sekarang diberi sufiks -2/-3 bila sudah dipakai album lain; album yang
        // sedang disunting tidak menabrak dirinya sendiri.
        $slug = Slug::unik('media_galeri_album', $this->judul_album, $this->editAlbumId, 'slug', 200);

        if ($this->editAlbumId) {
            $album = GaleriAlbum::findOrFail($this->editAlbumId);
            $album->update([
                'judul_album'    => $this->judul_album,
                'slug'           => $slug,
                'deskripsi'      => $this->deskripsi_album,
                'gambar_sampul'  => $pathSampul,
                'tanggal_kegiatan' => $this->tanggal_kegiatan,
                'lokasi'         => $this->lokasi,
                'status_tampil'  => $this->status_tampil,
            ]);
            $albumId = $album->id;
            session()->flash('pesan', 'Album galeri berhasil diperbarui!');
        } else {
            $album = GaleriAlbum::create([
                'id'           => (string) Str::uuid(),
                'judul_album'  => $this->judul_album,
                'slug'         => $slug,
                'deskripsi'    => $this->deskripsi_album,
                'gambar_sampul'=> $pathSampul,
                'tanggal_kegiatan' => $this->tanggal_kegiatan,
                'lokasi'       => $this->lokasi,
                'status_tampil'=> $this->status_tampil,
            ]);
            $albumId = $album->id;
            session()->flash('pesan', 'Album baru berhasil dibuat!');
        }

        // Jika ada foto tambahan yang diunggah secara bulk di dalam form album
        if (!empty($this->uploadAlbumBulkFoto)) {
            $hasilFoto = $this->unggahBulkFoto($this->uploadAlbumBulkFoto, $albumId, '', $this->deskripsi_album);

            if ($hasilFoto['berhasil'] > 0) {
                session()->flash('pesan', 'Album tersimpan & ' . $this->pesanBulkFoto($hasilFoto, $album->judul_album));
            } else {
                // Album-nya sudah pasti tersimpan; hanya fotonya yang ditolak, jadi
                // dilaporkan apa adanya (bukan dihitung sukses).
                session()->flash('pesan', 'Album "' . $album->judul_album . '" tersimpan, tetapi tidak ada foto yang berhasil diunggah. ' . implode(' ', $hasilFoto['gagal']));
            }
        }

        $this->setFilterAlbum($albumId);
        $this->tabAktif = 'foto';
        $this->kembaliKeTabel();
    }

    public function hapusAlbum(string $id): void
    {
        $album = GaleriAlbum::findOrFail($id);
        $judul = $album->judul_album;

        // Kunci objek dikumpulkan lebih dulu: album_id pada media_galeri_foto punya
        // ON DELETE CASCADE, jadi foto ikutan hilang bersama baris albumnya.
        $kunci = [$album->gambar_sampul];
        foreach ($album->foto as $foto) {
            $kunci[] = $foto->gambar_url;
        }

        // RONDE 8 butir 5 (M-8): DELETE dulu supaya pasti bahwa baris yang menjadi rujukan
        // objek sudah tidak ada; baru setelah itu berkas sampul dan foto dibersihkan.
        $album->delete();

        $storage = app(StorageService::class);
        foreach (array_filter($kunci) as $path) {
            $storage->hapusFile($path);
        }

        session()->flash('pesan', 'Album "' . Str::limit($judul, 35) . '" berhasil dihapus.');
    }

    public function resetAlbum(): void
    {
        $this->editAlbumId    = null;
        $this->judul_album    = '';
        $this->deskripsi_album= '';
        $this->gambar_sampul  = '';
        $this->tanggal_kegiatan = date('Y-m-d');
        $this->lokasi         = '';
        $this->status_tampil  = true;
        $this->uploadSampul   = null;
        $this->uploadAlbumBulkFoto = [];
    }

    public function render()
    {
        $albumList = GaleriAlbum::withCount('foto')->orderBy('judul_album')->get();
        $polaCari = Pencarian::polaLike($this->cari);

        $queryFoto = GaleriFoto::with('album')
            ->when($this->albumDipilih !== 'Semua', fn($q) => $q->where('album_id', $this->albumDipilih))
            ->when($polaCari, fn($q, $p) => $q->where(fn($sub) => $sub->where('judul_foto', 'like', $p)->orWhere('keterangan_foto', 'like', $p)))
            ->orderBy($this->sortField, $this->sortDirection);

        $queryAlbum = GaleriAlbum::withCount('foto')
            ->when($this->albumStatusFilter === 'publik', fn($q) => $q->where('status_tampil', true))
            ->when($this->albumStatusFilter === 'draft', fn($q) => $q->where('status_tampil', false))
            ->when($polaCari, fn($q, $p) => $q->where(fn($sub) => $sub->where('judul_album', 'like', $p)->orWhere('deskripsi', 'like', $p)))
            ->orderBy($this->albumSortField, $this->albumSortDirection);

        return view('livewire.backend.galeri.galeri-kelola', [
            'albumList'   => $albumList,
            'fotoList'    => $queryFoto->paginate($this->perPage, ['*'], 'fotoPage'),
            'daftarAlbum' => $queryAlbum->paginate($this->perPage, ['*'], 'albumPage'),
            'totalFoto'   => GaleriFoto::count(),
            'totalAlbum'  => GaleriAlbum::count(),
            'totalAlbumAktif' => GaleriAlbum::where('status_tampil', true)->count(),
        ]);
    }
}
