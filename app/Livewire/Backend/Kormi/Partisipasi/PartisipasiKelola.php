<?php

namespace App\Livewire\Backend\Kormi\Partisipasi;

use App\Models\Kormi\PartisipasiAktivitas;
use App\Models\Kormi\Inorga;
use App\Models\Master\Kecamatan;
use App\Models\Master\DesaKelurahan;
use App\Services\StorageService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.admin')]
#[Title('Log Partisipasi Warga - KORMI CMS')]
class PartisipasiKelola extends Component
{
    use WithPagination;

    /** Nilai status_verifikasi yang boleh ditulis dari layar verifikasi. */
    protected const STATUS_DIIZINKAN = ['valid', 'pending_review', 'ditolak'];

    /** Kolom milik baris aktivitas yang menyimpan kunci objek di disk. */
    protected const BERKAS_KOLOM = ['foto_kegiatan', 'foto_daftar_hadir'];

    public string $cari = '';
    public string $metodeDipilih = 'Semua'; // 'Semua', 'mandiri', 'via_duta'
    public string $statusDipilih = 'Semua'; // 'Semua', 'valid', 'pending_review', 'ditolak'
    public string $kecamatanDipilih = 'Semua';
    public string $inorgaDipilih = 'Semua';
    public int $perPage = 10;

    // Sorting
    public string $sortField = 'tanggal_aktivitas';
    public string $sortDirection = 'desc';

    // Modal Detail & Verifikasi
    public bool $tampilkanModalDetail = false;

    /**
     * RONDE 8 butir 1 (pola EventKelola Ronde 6): dulu properti ini berbentuk
     * `public ?PartisipasiAktivitas $aktivitasTerpilih`. Model di properti publik ikut
     * tersintesis ke snapshot Livewire, sehingga saat hidrasi ModelSynth::set() memanggil
     * findOrFail() SEBELUM aksi apa pun dijalankan. Kalau barisnya dihapus dari tab lain,
     * permintaan berikutnya langsung balas 404 ModelNotFoundException — guard di dalam
     * method tidak pernah sempat jalan dan seluruh tombol halaman mati.
     * Sekarang hanya id yang ikut disinkronkan; modelnya dibaca lewat aktivitasTerpilih()
     * memakai find() sehingga baris yang hilang menghasilkan null, bukan exception.
     * $aktivitasId ikut dihapus: hanya ditulis di bukaDetail(), tidak dibaca di mana pun.
     */
    public ?string $aktivitasTerpilihId = null;
    public string $alasanPenolakan = '';

    // Bulk selection
    public array $selectedRows = [];
    public bool $selectAll = false;

    public function updatedCari(): void
    {
        $this->resetPage();
        $this->kosongkanSeleksi();
    }

    public function updatedMetodeDipilih(): void
    {
        $this->resetPage();
        $this->kosongkanSeleksi();
    }

    public function updatedStatusDipilih(): void
    {
        $this->resetPage();
        $this->kosongkanSeleksi();
    }

    public function updatedKecamatanDipilih(): void
    {
        $this->resetPage();
        $this->kosongkanSeleksi();
    }

    public function updatedInorgaDipilih(): void
    {
        $this->resetPage();
        $this->kosongkanSeleksi();
    }

    /**
     * "Pilih semua" harus benar-benar memilih, bukan hanya mencentang (M-12).
     *
     * Sebelumnya properti selectAll hanya menyalakan checkbox di header tabel sementara
     * selectedRows tetap kosong, jadi bilah aksi massal (@if(!empty($selectedRows))) tidak
     * pernah muncul dan Setujui Massal / Hapus tidak bekerja sama sekali. Pola ini sama
     * dengan UnduhanKelola::updatedPilihSemua dan EventKelola::updatedPilihSemua: id diambil
     * dari query TERFILTER (bukan hanya halaman yang tampil) supaya aksi massal bekerja pada
     * seluruh hasil yang dilihat pengguna.
     */
    public function updatedSelectAll(bool $value): void
    {
        $this->selectedRows = $value
            ? $this->queryTerfilter()->pluck('id')->map(fn($id) => (string) $id)->toArray()
            : [];
    }

    /**
     * Setiap perubahan filter menutup seleksi: tanpa ini, id hasil "pilih semua" dari filter
     * lama tetap ikut diproses bulkVerifikasi/bulkHapus obwohl barisnya sudah tidak tampil.
     */
    protected function kosongkanSeleksi(): void
    {
        $this->selectedRows = [];
        $this->selectAll = false;
    }

    public function sortBy(string $field): void
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }
    }

    /**
     * Model modal dibaca saat render, bukan disimpan di snapshot. Relation dimuat agar
     * 13 pemakaian $aktivitasTerpilih di blade tetap terisi seperti sebelumnya.
     * Mengembalikan null bila barisnya sudah tidak ada (dihapus tab lain / purge).
     */
    public function aktivitasTerpilih(): ?PartisipasiAktivitas
    {
        if ($this->aktivitasTerpilihId === null || $this->aktivitasTerpilihId === '') {
            return null;
        }

        return PartisipasiAktivitas::with(['pengguna', 'duta', 'inorga', 'kecamatan', 'desa', 'sapras'])
            ->find($this->aktivitasTerpilihId);
    }

    /**
     * Snapshot hanya membawa id, jadi baris yang dihapus di tab lain tidak bisa
     * membuat hidrasi melempar 404. Saat komponen dipulihkan dan modal masih terbuka,
     * keberadaan barisnya dicek dulu: kalau sudah hilang, modal ditutup dan pengguna
     * mendapat pesan Indonesia (bukan halaman error).
     */
    public function hydrate(): void
    {
        if ($this->tampilkanModalDetail) {
            $this->pastikanAktivitasTerpilihAda();
        }
    }

    /**
     * Guard untuk aksi yang bergantung pada isi modal: baris hilang -> modal ditutup,
     * pesan Indonesia, tidak ada exception. Nilai true berarti modal masih boleh dipakai.
     */
    protected function pastikanAktivitasTerpilihAda(): bool
    {
        if ($this->aktivitasTerpilihId && PartisipasiAktivitas::whereKey($this->aktivitasTerpilihId)->exists()) {
            return true;
        }

        $this->tampilkanModalDetail = false;
        $this->aktivitasTerpilihId = null;
        session()->flash('pesan', 'Catatan aktivitas tersebut sudah tidak ada di sistem, daftar telah diperbarui.');

        return false;
    }

    public function bukaDetail(string $id): void
    {
        $aktivitas = PartisipasiAktivitas::with(['pengguna', 'duta', 'inorga', 'kecamatan', 'desa', 'sapras'])->find($id);

        if (! $aktivitas) {
            $this->tampilkanModalDetail = false;
            $this->aktivitasTerpilihId = null;
            session()->flash('pesan', 'Catatan aktivitas itu sudah tidak ada di daftar. Daftar telah diperbarui.');

            return;
        }

        $this->aktivitasTerpilihId = $id;
        $this->alasanPenolakan = $aktivitas->alasan_penolakan ?? '';
        $this->tampilkanModalDetail = true;
    }

    /**
     * Verifikasi manual. Dulu findOrFail() -> baris hilang berarti 404. Sekarang id dan
     * status divalidasi lebih dulu (rule exists + whitelist enum), jadi pemanggilan basi
     * menghasilkan pesan Indonesia tanpa exception dan tanpa menulis apa pun.
     */
    public function verifikasi(string $id, string $status): void
    {
        if (! in_array($status, self::STATUS_DIIZINKAN, true)) {
            $this->addError('status', 'Status verifikasi tersebut tidak dikenal.');
            session()->flash('pesan', 'Status verifikasi tersebut tidak dikenal, jadi tidak ada yang diubah.');

            return;
        }

        if (! PartisipasiAktivitas::whereKey($id)->exists()) {
            $this->addError('aktivitasTerpilihId', 'Catatan aktivitas itu sudah tidak ada di daftar. Muat ulang halaman lalu pilih ulang.');
            if ($this->aktivitasTerpilihId === $id) {
                $this->tampilkanModalDetail = false;
                $this->aktivitasTerpilihId = null;
                session()->flash('pesan', 'Catatan aktivitas tersebut sudah tidak ada di sistem, daftar telah diperbarui.');
            }

            return;
        }

        $aktivitas = PartisipasiAktivitas::find($id);
        $aktivitas->update([
            'status_verifikasi' => $status,
            'diverifikasi_oleh' => auth()->id(),
            'alasan_penolakan' => $status === 'ditolak' ? $this->alasanPenolakan : null,
        ]);

        $statusText = $status === 'valid' ? 'disetujui (valid)' : ($status === 'ditolak' ? 'ditolak' : 'pending');
        session()->flash('pesan', "Status aktivitas olahraga berhasil diubah menjadi {$statusText}!");
        $this->tampilkanModalDetail = false;
    }

    public function bulkVerifikasi(string $status): void
    {
        if (empty($this->selectedRows)) {
            return;
        }

        if (! in_array($status, self::STATUS_DIIZINKAN, true)) {
            $this->addError('status', 'Status verifikasi tersebut tidak dikenal.');
            session()->flash('pesan', 'Status verifikasi tersebut tidak dikenal, jadi tidak ada yang diubah.');

            return;
        }

        $count = PartisipasiAktivitas::whereIn('id', $this->selectedRows)->update([
            'status_verifikasi' => $status,
            'diverifikasi_oleh' => auth()->id(),
        ]);

        $statusText = $status === 'valid' ? 'disetujui (valid)' : ($status === 'ditolak' ? 'ditolak' : 'pending');
        session()->flash('pesan', "{$count} data aktivitas berhasil diubah menjadi {$statusText} secara massal!");
        $this->kosongkanSeleksi();
    }

    public function hapus(string $id): void
    {
        $aktivitas = PartisipasiAktivitas::find($id);

        if (! $aktivitas) {
            if ($this->aktivitasTerpilihId === $id) {
                $this->tampilkanModalDetail = false;
                $this->aktivitasTerpilihId = null;
            }
            session()->flash('pesan', 'Catatan aktivitas itu sudah tidak ada di daftar. Daftar telah diperbarui.');

            return;
        }

        $aktivitas->delete();

        // Pembersihan berkas sesudah state basis data pasti (M-9).
        $this->bersihkanBerkasMilikBaris([$aktivitas]);

        if ($this->aktivitasTerpilihId === $id) {
            $this->tampilkanModalDetail = false;
            $this->aktivitasTerpilihId = null;
        }

        session()->flash('pesan', 'Catatan aktivitas olahraga berhasil dihapus!');
    }

    public function bulkHapus(): void
    {
        if (empty($this->selectedRows)) {
            return;
        }

        // Ambil baris terpilih lebih dulu supaya kunci objeknya eksplisit, bukan hasil
        // sapuan prefix/glob — tidak ada berkas milik baris lain yang bisa ikut terhapus.
        $barisTerpilih = PartisipasiAktivitas::whereIn('id', $this->selectedRows)
            ->get(['id', ...self::BERKAS_KOLOM]);

        $count = PartisipasiAktivitas::whereIn('id', $this->selectedRows)->delete();

        $terhapus = $this->bersihkanBerkasMilikBaris($barisTerpilih);

        session()->flash('pesan', "{$count} data aktivitas berhasil dihapus!"
            . ($terhapus > 0 ? " {$terhapus} berkas ikut dibersihkan." : ''));
        $this->kosongkanSeleksi();
        $this->resetPage();
    }

    /**
     * RONDE 8 butir 4 (M-9): hapus() memakai SoftDeletes, jadi setelah delete barisnya MASIH
     * ada di tabel (dihapus_pada terisi) dan kunci objeknya masih terpakai — menghapus objek
     * pada titik itu akan membuat foto hilang saat baris dipulihkan. Karena itu pembersihan
     * dijalankan SETELAH operasi basis data dan hanya untuk baris yang benar-benar sudah tidak
     * ada di tabel (hard delete / purge). Tidak ada sapuan prefix, tidak ada array_diff.
     * Mengembalikan jumlah objek yang terhapus.
     */
    protected function bersihkanBerkasMilikBaris(iterable $baris): int
    {
        $storage = app(StorageService::class);
        $terhapus = 0;

        foreach ($baris as $b) {
            if (PartisipasiAktivitas::withTrashed()->whereKey($b->id)->exists()) {
                continue;
            }

            foreach (self::BERKAS_KOLOM as $kolom) {
                $path = $b->{$kolom} ?? null;

                if (! is_string($path) || $path === '' || str_starts_with($path, 'http')) {
                    continue;
                }

                // Kunci yang masih dirujuk baris lain tidak boleh dibuang — dicek di SEMUA kolom
                // berkas, karena kunci yang sama bisa tersimpan di kolom berbeda (mis. salinan
                // entri menyalin foto kegiatan ke kolom daftar hadir).
                $masihDirujuk = PartisipasiAktivitas::withTrashed()
                    ->where('id', '!=', $b->id)
                    ->where(function ($q) use ($path) {
                        foreach (self::BERKAS_KOLOM as $kolomLain) {
                            $q->orWhere($kolomLain, $path);
                        }
                    })
                    ->exists();

                if (! $masihDirujuk && $storage->hapusFile($path)) {
                    $terhapus++;
                }
            }
        }

        return $terhapus;
    }

    /**
     * Satu sumber kebenaran untuk daftar aktivitas: dipakai render() dan updatedSelectAll()
     * sehingga yang dipilih massal selalu sama dengan yang disaring di layar.
     */
    protected function queryTerfilter()
    {
        return PartisipasiAktivitas::with(['pengguna', 'duta', 'inorga', 'kecamatan', 'desa'])
            ->when($this->metodeDipilih !== 'Semua', fn($q) => $q->where('metode_pencatatan', $this->metodeDipilih))
            ->when($this->statusDipilih !== 'Semua', fn($q) => $q->where('status_verifikasi', $this->statusDipilih))
            ->when($this->kecamatanDipilih !== 'Semua', fn($q) => $q->where('kecamatan_id', $this->kecamatanDipilih))
            ->when($this->inorgaDipilih !== 'Semua', fn($q) => $q->where('inorga_id', $this->inorgaDipilih))
            ->when($this->cari, function ($q) {
                $q->where(function ($sub) {
                    $sub->where('nama_aktivitas', 'like', '%' . $this->cari . '%')
                        ->orWhere('nama_tempat', 'like', '%' . $this->cari . '%')
                        ->orWhereHas('pengguna', fn($p) => $p->where('nama_lengkap', 'like', '%' . $this->cari . '%'))
                        ->orWhereHas('duta', fn($d) => $d->where('nama_lengkap', 'like', '%' . $this->cari . '%'));
                });
            })
            ->orderBy($this->sortField, $this->sortDirection);
    }

    public function render()
    {
        $daftarAktivitas = $this->queryTerfilter()->paginate($this->perPage);

        return view('livewire.backend.kormi.partisipasi.partisipasi-kelola', [
            'daftarAktivitas' => $daftarAktivitas,
            'daftarKecamatan' => Kecamatan::orderBy('nama_kecamatan')->get(),
            'daftarInorga' => Inorga::orderBy('nama_inorga')->get(),
            'totalEntri' => PartisipasiAktivitas::count(),
            'totalMandiri' => PartisipasiAktivitas::where('metode_pencatatan', 'mandiri')->count(),
            'totalViaDuta' => PartisipasiAktivitas::where('metode_pencatatan', 'via_duta')->count(),
            'totalPartisipan' => PartisipasiAktivitas::sum('jumlah_peserta'),
            // Model modal dikirim dari render (bukan properti publik) supaya blade tidak perlu
            // diubah dan baris yang hilang cukup menjadi null, bukan 404 saat hidrasi.
            'aktivitasTerpilih' => $this->tampilkanModalDetail ? $this->aktivitasTerpilih() : null,
        ]);
    }
}
