<?php

namespace App\Livewire\Frontend\Unduhan;

use Livewire\Component;
use Livewire\WithPagination;
use App\Models\Content\Unduhan;
use App\Models\Content\KategoriUnduhan;

class UnduhanIndex extends Component
{
    use WithPagination;

    public string $cari = '';
    public string $kategoriDipilih = 'Semua';

    /** Pesan Indonesia bila berkas tidak bisa diunduh (dipakai juga oleh event browser). */
    public string $pesanUnduhan = '';

    public function updatingCari()
    {
        $this->resetPage();
    }

    /**
     * Melayani tombol "Unduh Berkas": mencetak URL bertanda tangan dari disk upload lalu
     * me-redirect browser ke sana dengan nama berkas asli. Berkas yang hilang atau belum
     * pernah diunggah dilaporkan dengan pesan Indonesia, bukan error 500 atau redirect senyap.
     */
    public function unduhBerkas(string $id)
    {
        $dokumen = Unduhan::find($id);

        if (!$dokumen) {
            $this->setMessage('Dokumen tidak ditemukan. Silakan pilih dokumen lain.');

            return null;
        }

        if (empty($dokumen->berkas_path)) {
            $this->setMessage('Berkas "' . $dokumen->judul_dokumen . '" belum tersedia untuk diunduh. Hubungi administrator bila dokumen ini seharusnya sudah lengkap.');

            return null;
        }

        /** @var \App\Services\StorageService $storage */
        $storage = app(\App\Services\StorageService::class);

        if (!$storage->isUrlEksternal($dokumen->berkas_path) && !$storage->exists($dokumen->berkas_path)) {
            $this->setMessage('Berkas "' . $dokumen->judul_dokumen . '" tidak tersedia di penyimpanan. Silakan coba beberapa saat lagi atau hubungi administrator.');

            return null;
        }

        $url = $dokumen->tautan_unduhan;

        if (empty($url)) {
            report(new \RuntimeException('URL unduhan gagal dicetak untuk berkas ' . $dokumen->berkas_path . '.'));
            $this->setMessage('Berkas sementara tidak dapat dibuat. Silakan muat ulang halaman lalu coba lagi.');

            return null;
        }

        $dokumen->increment('jumlah_unduhan');

        return redirect()->away($url);
    }

    private function setMessage(string $pesan): void
    {
        $this->pesanUnduhan = $pesan;

        $this->dispatch('unduh-berkas-gagal', pesan: $pesan);
    }

    public function render()
    {
        $kategoriList = KategoriUnduhan::orderBy('nama_kategori')->get();

        $dokumenList = Unduhan::with('kategori')
            ->where('status_publik', true)
            ->when($this->kategoriDipilih !== 'Semua', function ($q) {
                $q->whereHas('kategori', fn($k) => $k->where('slug', $this->kategoriDipilih));
            })
            ->when($this->cari !== '', function ($q) {
                $q->where('judul_dokumen', 'like', '%' . $this->cari . '%');
            })
            ->latest('dibuat_pada')
            ->paginate(10);

        return view('livewire.frontend.unduhan.unduhan-index', [
            'kategoriList' => $kategoriList,
            'dokumenList' => $dokumenList,
        ])->layout('components.layouts.app', ['title' => 'Pusat Unduhan - KORMI Kabupaten Bandung']);
    }
}
