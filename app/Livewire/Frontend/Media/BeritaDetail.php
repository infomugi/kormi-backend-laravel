<?php

namespace App\Livewire\Frontend\Media;

use App\Models\Content\Berita;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Component;

class BeritaDetail extends Component
{
    public string $slug;

    public function mount(string $slug): void
    {
        $this->slug = $slug;
    }

    protected function dataTampilan(): array
    {
        $berita = Berita::with('kategori', 'penulis')
            ->where('slug', $this->slug)
            ->where('status_publikasi', 'published')
            ->firstOrFail();

        // Kenaikan jumlah_dilihat TIDAK boleh menggeser diperbarui_pada.
        //
        // Ada dua sumber pergeseran dan keduanya harus ditutup:
        //  1. Eloquent: Builder::increment() menambah kolom updated_at lewat
        //     addUpdatedAtColumn() — kecuali kolom itu sudah ada di array $extra,
        //     yang kita lakukan di sini.
        //  2. MySQL: media_berita.diperbarui_pada dibuat sebagai
        //     `TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
        //     (lihat information_schema.COLUMNS.EXTRA = "on update
        //     CURRENT_TIMESTAMP"), jadi SETIAP UPDATE baris — termasuk increment
        //     yang tidak menyebut kolom itu — menimpa nilainya di level server.
        //     Model::withoutTimestamps() saja tidak cukup karena perintah SQL-nya
        //     tetap UPDATE dan MySQL yang menambahkan nilainya.
        //     Cara mengamankannya: tulis ulang kolom itu dengan nilai dirinya
        //     sendiri pada UPDATE yang sama — MySQL tidak menjalankan auto-update
        //     untuk kolom yang di-set secara eksplisit.
        //
        // Lewat query builder (bukan $berita->increment()): Model::increment
        // memanggil forceFill($extra) sehingga atribut di memori ikut berisi
        // Expression dan $berita->diperbarui_pada tidak bisa diparse Carbon lagi.
        //
        // Tanpa ini, artikel produksi berubah "diperbarui" setiap kali dibaca
        // (QA: 11:02:09 -> 11:02:18 tanpa perubahan isi), sehingga
        // article:modified_time dan <lastmod> sitemap ikut bergeser terus.
        // Alternatif bersihnya adalah menghapus ON UPDATE CURRENT_TIMESTAMP dari
        // skema, tetapi migrasi tidak boleh dijalankan pada tahap ini.
        Berita::query()
            ->whereKey($berita->getKey())
            ->increment('jumlah_dilihat', 1, [
                'diperbarui_pada' => DB::raw('diperbarui_pada'),
            ]);

        // increment() lewat query builder tidak menyinkronkan atribut di memori;
        // samakan angka yang ditampilkan pada render ini.
        $berita->setAttribute('jumlah_dilihat', (int) $berita->jumlah_dilihat + 1);

        $beritaTerkait = Berita::with('kategori')
            ->where('id', '!=', $berita->id)
            ->where('kategori_id', $berita->kategori_id)
            ->where('status_publikasi', 'published')
            ->limit(3)
            ->get();

        return [
            'berita' => $berita,
            'beritaTerkait' => $beritaTerkait,
        ];
    }

    public function render()
    {
        $data = $this->dataTampilan();

        return view('livewire.frontend.media.berita-detail', $data)
            ->layout('components.layouts.app', ['title' => $data['berita']->judul . ' - KORMI Kabupaten Bandung']);
    }
}
