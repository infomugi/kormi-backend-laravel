<?php

namespace App\Livewire\Backend\Kormi\Apmo;

use App\Livewire\Frontend\Kormi\Tentang\DutaOlahragaDaftar;
use App\Models\Kormi\DutaOlahraga;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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
        abort_unless(auth()->check() && auth()->user()->isSuperAdmin(), 403);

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
