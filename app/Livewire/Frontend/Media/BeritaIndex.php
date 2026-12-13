<?php

namespace App\Livewire\Frontend\Media;

use App\Models\Content\Berita;
use App\Models\Content\KategoriBerita;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Title('Berita & Artikel - KORMI Kabupaten Bandung')]
class BeritaIndex extends Component
{
    use WithPagination;

    #[Url(as: 'kategori')]
    public string $kategoriDipilih = 'Semua';

    #[Url(as: 'cari')]
    public string $cari = '';

    public function filterKategori(string $slug): void
    {
        $this->kategoriDipilih = $slug;
        $this->resetPage();
    }

    public function updatedCari(): void
    {
        $this->resetPage();
    }

    protected function dataTampilan(): array
    {
        $kategoriList = KategoriBerita::orderBy('nama_kategori')->get();

        $query = Berita::with('kategori', 'penulis')
            ->where('status_publikasi', 'published')
            ->orderByDesc('tanggal_publikasi');

        if ($this->kategoriDipilih !== 'Semua') {
            $query->whereHas('kategori', function ($q) {
                $q->where('slug', $this->kategoriDipilih);
            });
        }

        if (!empty($this->cari)) {
            $query->where(function ($q) {
                $q->where('judul', 'like', '%' . $this->cari . '%')
                  ->orWhere('ringkasan', 'like', '%' . $this->cari . '%');
            });
        }

        $beritaList = $query->paginate(6);
        $beritaUtama = Berita::with('kategori')
            ->where('status_publikasi', 'published')
            ->where('status_unggulan', true)
            ->first() ?? Berita::with('kategori')->where('status_publikasi', 'published')->first();

        /*
        | Aturan canonical daftar berita:
        | - Parameter pencarian (cari/search/q) tidak boleh menggeser canonical;
        |   hasil pencarian menunjuk ke daftar dasar.
        | - Kategori yang dikenal menunjuk ke dirinya sendiri dengan query yang
        |   dinormalkan (hanya kategori + page), parameter lain diabaikan.
        | - Halaman 1 selalu canonical tanpa ?page; halaman >=2 menunjuk dirinya.
        | - Halaman di luar jumlah halaman nyata: canonical ke basis + noindex,follow.
        */
        $cariAktif = trim((string) request()->query('cari', '')) !== '';
        $kategoriDiminta = (string) request()->query('kategori', '');
        $kategoriAktif = ($kategoriDiminta !== '' && $kategoriDiminta !== 'Semua')
            ? $kategoriList->firstWhere('slug', $kategoriDiminta)
            : null;
        $halaman = $beritaList->currentPage();

        // Halaman di luar rentang nyata (mis. /berita?page=99 saat hanya ada 3
        // halaman) menampilkan daftar kosong. Halaman itu tidak boleh menjadi
        // entri indexable dan tidak boleh punya canonical sendiri: ia menunjuk
        // ke basis daftar (atau basis kategori), ditandai noindex,follow, dan
        // tanpa rel prev/next. Tidak ada redirect dan tidak ada perubahan UI.
        $halamanLewat = $halaman > max(1, $beritaList->lastPage());

        // Parameter yang boleh muncul di canonical hanyalah page dan kategori
        // (kategori hanya bila slug-nya dikenal). Pencarian dan parameter asing
        // lain tidak boleh membuat URL kanonik berbeda-beda.
        $parameterDikenal = ['page'];

        if ($kategoriAktif) {
            $parameterDikenal[] = 'kategori';
        }

        $adaParameterAsing = false;

        foreach (array_keys(request()->query()) as $kunci) {
            if (! in_array($kunci, $parameterDikenal, true)) {
                $adaParameterAsing = true;
                break;
            }
        }

        $batasiHalaman = $cariAktif || $adaParameterAsing || $halamanLewat;

        $urlHalaman = function (int $nomor) use ($kategoriAktif, $batasiHalaman): ?string {
            if ($batasiHalaman) {
                return null;
            }

            $query = [];

            if ($kategoriAktif) {
                $query['kategori'] = $kategoriAktif->slug;
            }

            if ($nomor > 1) {
                $query['page'] = $nomor;
            }

            return $query === [] ? route('berita') : route('berita') . '?' . http_build_query($query);
        };

        // Basis daftar: tanpa ?page, ?kategori hanya bila slug-nya dikenal.
        $urlBasis = $kategoriAktif
            ? route('berita') . '?' . http_build_query(['kategori' => $kategoriAktif->slug])
            : route('berita');

        $kanonik = $urlHalaman($halaman) ?? $urlBasis;

        $judulSeo = $kategoriAktif
            ? 'Berita Kategori ' . $kategoriAktif->nama_kategori
            : 'Berita & Artikel';

        if ($halaman > 1 && ! $batasiHalaman) {
            $judulSeo .= ' — Halaman ' . $halaman;
        }

        $deskripsiSeo = $kategoriAktif
            ? 'Kumpulan berita kategori ' . $kategoriAktif->nama_kategori . ' dari KORMI Kabupaten Bandung: liputan kegiatan, prestasi, dan informasi olahraga masyarakat.'
            : 'Kumpulan berita dan artikel terbaru seputar olahraga rekreasi masyarakat, prestasi pegiat, agenda, dan kebijakan KORMI Kabupaten Bandung.';

        // og:image daftar berita hanya memakai sampul yang disajikan rute stabil
        // /berita/{slug}/gambar. Sampul berupa URL eksternal (mis. stok foto
        // Unsplash) tidak dianggap hero yang tahan lama, sehingga jatuh ke
        // gambar brand bawaan pada komponen meta.
        $gambarSeo = null;
        $gambarAltSeo = null;

        if ($beritaUtama) {
            $berkasGambar = trim((string) $beritaUtama->gambar_utama);
            $gambarEksternal = str_starts_with($berkasGambar, 'http://')
                || str_starts_with($berkasGambar, 'https://');

            if ($berkasGambar !== '' && ! $gambarEksternal) {
                $gambarSeo = route('berita.gambar', ['slug' => $beritaUtama->slug]);
                $gambarAltSeo = $beritaUtama->judul;
            }
        }

        return [
            'kategoriList' => $kategoriList,
            'beritaList' => $beritaList,
            'beritaUtama' => $beritaUtama,
            'kanonikSeo' => $kanonik,
            'robotsSeo' => $halamanLewat ? 'noindex,follow' : 'index,follow,max-image-preview:large',
            'judulSeo' => $judulSeo,
            'deskripsiSeo' => $deskripsiSeo,
            'gambarSeo' => $gambarSeo,
            'gambarAltSeo' => $gambarAltSeo,
            'tautanSebelumSeo' => $halaman > 1 ? $urlHalaman($halaman - 1) : null,
            'tautanBerikutSeo' => $beritaList->hasMorePages() ? $urlHalaman($halaman + 1) : null,
        ];
    }

    public function render()
    {
        $data = $this->dataTampilan();

        return view('livewire.frontend.media.berita-index', $data)
            ->layout('components.layouts.app')
            ->title($data['judulSeo'] . ' - KORMI Kabupaten Bandung');
    }
}
