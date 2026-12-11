<?php

namespace App\Livewire\Mobile;

use Livewire\Attributes\Layout;

#[Layout('components.layouts.mobile')]
class BeritaDetail extends \App\Livewire\Frontend\Media\BeritaDetail
{
    public function render()
    {
        $data = $this->dataTampilan();

        // Judul harus spesifik artikel (sebelumnya generik "Berita - ..." sehingga
        // judul halaman mobile tidak bisa dibedakan satu sama lain di hasil pencarian).
        return view('livewire.mobile.berita-detail', $data)
            ->title($data['berita']->judul . ' - KORMI Kabupaten Bandung');
    }
}
