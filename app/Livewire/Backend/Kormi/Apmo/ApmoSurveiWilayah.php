<?php

namespace App\Livewire\Backend\Kormi\Apmo;

use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.admin')]
#[Title('Monitoring Survei APMO per Wilayah - KORMI CMS')]
class ApmoSurveiWilayah extends Component
{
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

        return route('admin.apmo.wilayah.export', $param);
    }

    public function render(RekapSurveiApmoWilayah $rekap)
    {
        $data = $rekap->rekap();

        if ($this->tab === 'duta') {
            // Tab rekap duta tidak membuka rincian isian: semua baris berasal dari master desa
            // dan peta duta yang sama dengan tab desa, lalu disaring status dan kata kunci.
            return view('livewire.backend.kormi.apmo.apmo-survei-wilayah', [
                'baris' => $this->barisDuta($data['desa']),
                'ringkasan' => $data['ringkasan'],
                'kecamatanAktif' => null,
                'desaBuka' => [],
                'desaAktif' => null,
                'isian' => ['total' => 0, 'baris' => []],
                'kolomIsian' => KolomLaporanApmo::kolomIsian(),
                // Rekap duta tidak diekspor: berkas Excel wilayah sudah memuat kolom duta,
                // sedangkan angka "tanpa/ganda" hanya bermakna di layar ini.
                'urlEksporRekap' => null,
                'urlEksporDesa' => null,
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
     * Baris tab "Rekap Duta": seluruh desa/kelurahan master dengan jumlah duta hasil peta
     * yang sama dengan tab desa.
     *
     * Saringan status memakai jumlah duta, bukan keberadaan kolom relasi, karena duta yang
     * belum disetujui atau tidak aktif memang tidak dihitung sebagai duta desa. Urutan "total"
     * pada tab ini berarti jumlah duta, bukan jumlah isian survei.
     *
     * @param  list<array<string, mixed>>  $desa
     * @return list<array<string, mixed>>
     */
    private function barisDuta(array $desa): array
    {
        $koleksi = collect($desa);

        $koleksi = match ($this->statusDuta) {
            'tanpa' => $koleksi->where('jumlah_duta', '=', 0),
            'ganda' => $koleksi->where('jumlah_duta', '>', 1),
            default => $koleksi,
        };

        if (trim($this->cari) !== '') {
            $kata = Str::lower(trim($this->cari));
            $koleksi = $koleksi->filter(fn ($item) => Str::contains(Str::lower($item['nama']), $kata)
                || ($item['wilayah'] && Str::contains(Str::lower($item['wilayah']), $kata)));
        }

        $kolomUtama = $this->urut === 'total' ? 'jumlah_duta' : 'nama';
        $arah = $this->arah === 'desc' ? 'desc' : 'asc';

        return $koleksi
            ->sortBy([[$kolomUtama, $arah], ['nama', 'asc'], ['wilayah', 'asc']])
            ->values()
            ->all();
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
