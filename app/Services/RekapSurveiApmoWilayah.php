<?php

namespace App\Services;

use App\Models\Kormi\AngketApmo;
use App\Models\Kormi\DutaOlahraga;
use App\Models\Master\DesaKelurahan;
use App\Models\Master\Kecamatan;
use App\Support\KolomLaporanApmo;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class RekapSurveiApmoWilayah
{
    /**
     * Batas default daftar isian yang diambil untuk satu blok detail. Satu blok hanya membuka
     * isian milik SATU desa, jadi angkanya tetap kecil; batas ini menjaga halaman tidak
     * melebar tak terkendali bila suatu saat satu desa punya isian ratusan.
     */
    public const BATAS_ISIAN = 50;

    /** Ukuran angkatan saat menuliskan daftar isian ke berkas ekspor. */
    public const UKURAN_ANGKATAN = 200;

    /**
     * Hasil rekap request ini. Komponen Livewire memanggil rekap() lebih dari sekali per
     * permintaan (tabel induk + blok desa + blok isian), dan tanpa memoisasi setiap panggilan
     * menjalankan ulang 6 query agregasi. Instances service dibuat per request (tidak dibinding
     * sebagai singleton), jadi simpanan ini tidak pernah menyeberang antar permintaan.
     *
     * @var array{kecamatan: array, desa: array, ringkasan: array}|null
     */
    private ?array $rekapTersimpan = null;

    /**
     * Simpanan petaDutaRinci(): dipanggil tiap render tab Rekap Duta, dan dua kali pada
     * permintaan yang juga menyiapkan tautan ekspor.
     *
     * @var Collection<string, list<array{id: string, nama: string, bank: string, rekening: string}>>|null
     */
    private ?Collection $petaDutaRinciTersimpan = null;

    /**
     * Rekap isian Survei APMO per kecamatan dan desa/kelurahan.
     *
     * @return array{kecamatan: array, desa: array, ringkasan: array}
     */
    public function rekap(): array
    {
        if ($this->rekapTersimpan !== null) {
            return $this->rekapTersimpan;
        }

        return $this->rekapTersimpan = $this->hitungRekap();
    }

    /**
     * @return array{kecamatan: array, desa: array, ringkasan: array}
     */
    private function hitungRekap(): array
    {
        $agregatKecamatan = $this->agregatKecamatan();
        $agregatDesa = $this->agregatDesa();

        $semuaKecamatan = Kecamatan::withCount('desaKelurahan')
            ->orderBy('nama_kecamatan')
            ->get(['id', 'nama_kecamatan']);

        $semuaDesa = DesaKelurahan::with('kecamatan:id,nama_kecamatan')
            ->orderBy('nama_desa_kelurahan')
            ->get(['id', 'kecamatan_id', 'nama_desa_kelurahan', 'jenis']);

        $desa = $this->rekapDesa($semuaDesa, $agregatDesa, $this->petaDuta());
        $kecamatan = $this->rekapKecamatan($semuaKecamatan, $agregatKecamatan, $desa);

        $kecamatanTerisi = collect($kecamatan)->where('total', '>', 0)->count();
        $desaTerisi = collect($desa)->where('total', '>', 0)->count();

        $kunciMaster = $semuaKecamatan
            ->map(fn (Kecamatan $kecamatan) => self::kunci($kecamatan->nama_kecamatan))
            ->flip();

        $isianTanpaWilayah = AngketApmo::where(fn ($q) => $q->whereNull('kecamatan')->orWhere('kecamatan', ''))->count();
        $isianTanpaMaster = $agregatKecamatan
            ->reject(fn ($baris, $kunci) => $kunciMaster->has($kunci))
            ->sum('total');

        // Angka rekap duta diturunkan dari baris desa yang sama dengan tabel, sehingga kartu
        // ringkasan, filter status, dan jumlah baris tidak mungkin berselisih.
        $koleksiDesa = collect($desa);
        $desaPunyaDuta = $koleksiDesa->where('jumlah_duta', '>', 0)->count();
        $desaTanpaDuta = $koleksiDesa->where('jumlah_duta', '=', 0)->count();
        $desaDutaGanda = $koleksiDesa->where('jumlah_duta', '>', 1)->count();

        return [
            'kecamatan' => $kecamatan,
            'desa' => $desa,
            'ringkasan' => [
                'totalIsian' => AngketApmo::count(),
                'kecamatanTerisi' => $kecamatanTerisi,
                'kecamatanTotal' => $semuaKecamatan->count(),
                'kecamatanBelum' => $semuaKecamatan->count() - $kecamatanTerisi,
                'desaTerisi' => $desaTerisi,
                'desaTotal' => $semuaDesa->count(),
                'desaBelum' => $semuaDesa->count() - $desaTerisi,
                'isianTanpaMaster' => (int) $isianTanpaMaster + $isianTanpaWilayah,
                'totalDuta' => (int) $koleksiDesa->sum('jumlah_duta'),
                'desaPunyaDuta' => $desaPunyaDuta,
                'desaTanpaDuta' => $desaTanpaDuta,
                'desaDutaGanda' => $desaDutaGanda,
            ],
        ];
    }

    /**
     * Daftar desa milik satu kecamatan untuk blok rinciannya.
     *
     * Disaring pada kecamatan_id (bukan nama) karena 22 nama desa berulang antar kecamatan,
     * lalu diurut dengan pembanding yang sama dengan tabel induk. Kata "cari" sengaja tidak
     * dipakai di sini: kecamatan induknya yang dipilih lewat hasil pencarian, sedangkan blok
     * anak harus menampilkan SELURUH desa kecamatan itu supaya rekapan tetap benar.
     *
     * @param  list<array<string, mixed>>  $desa
     * @return list<array<string, mixed>>
     */
    public function desaPerKecamatan(array $desa, string $kecamatanId, string $urut = 'nama', string $arah = 'asc'): array
    {
        $milikKecamatan = collect($desa)->where('kecamatan_id', $kecamatanId)->values()->all();

        return $this->urutkan($milikKecamatan, $urut, $arah);
    }

    public function saringDanUrut(array $baris, string $cari, string $urut, string $arah): array
    {
        $koleksi = collect($baris);

        if (trim($cari) !== '') {
            $kata = Str::lower(trim($cari));
            $koleksi = $koleksi->filter(fn ($item) => Str::contains(Str::lower($item['nama']), $kata)
                || ($item['wilayah'] && Str::contains(Str::lower($item['wilayah']), $kata)));
        }

        return $this->urutkan($koleksi->all(), $urut, $arah);
    }

    /**
     * Baris desa yang layak masuk tab "Rekap Duta".
     *
     * Saringan status memakai jumlah duta, bukan keberadaan kolom relasi, karena duta yang belum
     * disetujui atau tidak aktif memang tidak dihitung sebagai duta desa. Urutan "total" pada tab
     * ini berarti jumlah duta, bukan jumlah isian survei.
     *
     * Dipakai layar dan berkas ekspor bergantian supaya keduanya tidak bisa menyaring berbeda.
     *
     * @param  list<array<string, mixed>>  $desa
     * @param  string  $status  semua | tanpa | ganda
     * @return list<array<string, mixed>>
     */
    public function desaRekapDuta(array $desa, string $status, string $cari, string $urut, string $arah): array
    {
        $koleksi = collect($desa);

        $koleksi = match ($status) {
            'tanpa' => $koleksi->where('jumlah_duta', '=', 0),
            'ganda' => $koleksi->where('jumlah_duta', '>', 1),
            default => $koleksi,
        };

        return $this->saringDanUrutDuta($koleksi->all(), $cari, $urut, $arah);
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     * @return list<array<string, mixed>>
     */
    private function saringDanUrutDuta(array $baris, string $cari, string $urut, string $arah): array
    {
        $koleksi = collect($baris);

        if (trim($cari) !== '') {
            $kata = Str::lower(trim($cari));
            $koleksi = $koleksi->filter(fn ($item) => Str::contains(Str::lower($item['nama']), $kata)
                || ($item['wilayah'] && Str::contains(Str::lower($item['wilayah']), $kata)));
        }

        $kolomUtama = $urut === 'total' ? 'jumlah_duta' : 'nama';
        $arah = $arah === 'desc' ? 'desc' : 'asc';

        return $koleksi
            ->sortBy([[$kolomUtama, $arah], ['nama', 'asc'], ['wilayah', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Pembanding tunggal untuk semua daftar rekap: total > 0 dan nama menjadi kunci yang sama,
     * sehingga urutan di layar, di blok anak, dan di berkas Excel tidak bisa berbeda.
     *
     * @param  list<array<string, mixed>>  $baris
     * @return list<array<string, mixed>>
     */
    private function urutkan(array $baris, string $urut, string $arah): array
    {
        $arah = $arah === 'desc' ? 'desc' : 'asc';

        return collect($baris)
            ->sortBy($urut === 'total'
                ? [['total', $arah], ['nama', 'asc']]
                : [['nama', $arah], ['total', 'desc']])
            ->values()
            ->all();
    }

    private function agregatKecamatan(): Collection
    {
        return AngketApmo::query()
            ->selectRaw('LOWER(TRIM(kecamatan)) as kunci, COUNT(*) as total, MAX(dibuat_pada) as terakhir')
            ->whereNotNull('kecamatan')
            ->where('kecamatan', '!=', '')
            ->groupByRaw('LOWER(TRIM(kecamatan))')
            ->get()
            ->keyBy('kunci');
    }

    private function agregatDesa(): Collection
    {
        return AngketApmo::query()
            ->selectRaw('LOWER(TRIM(kecamatan)) as kunci_kecamatan, LOWER(TRIM(desa)) as kunci_desa, COUNT(*) as total, MAX(dibuat_pada) as terakhir')
            ->whereNotNull('desa')
            ->where('desa', '!=', '')
            ->groupByRaw('LOWER(TRIM(kecamatan)), LOWER(TRIM(desa))')
            ->get()
            ->keyBy(fn ($baris) => $baris->kunci_kecamatan.'|'.$baris->kunci_desa);
    }

    /**
     * Kueri dasar duta yang dihitung sebagai duta aktif sebuah desa.
     *
     * Aturan tampilnya sama dengan Tentang\DutaOlahragaIndex: hanya yang disetujui dan masih
     * aktif. Dipakai bersama oleh peta nama dan peta rekening supaya "siapa dihitung sebagai
     * duta" tidak pernah bisa berselisih antara jumlah di kartu KPI dan baris yang dirender.
     * Bukan relasi Kecamatan::dutaOlahraga(), karena kecamatan_id pada duta bisa berbeda dari
     * desanya.
     *
     * @param  list<string>  $kolom
     */
    private function kueriDuta(array $kolom): Builder
    {
        return DutaOlahraga::query()
            ->select($kolom)
            ->whereNotNull('desa_kelurahan_id')
            ->where('status_aktif', true)
            ->where('status_pendaftaran', DutaOlahraga::STATUS_DISETUJUI)
            ->orderBy('nama_lengkap');
    }

    /**
     * Peta id desa => daftar nama Duta Olahraga yang tampil di direktori publik.
     *
     * Hanya nama yang dipilih di sini: data pribadi duta (telepon, email, alamat, tanggal
     * lahir) tidak pernah ikut ke rekap level wilayah maupun ekspor desa/kelurahan. Rekening
     * dibaca terpisah lewat petaDutaRinci() dan hanya dipakai tab Rekap Duta.
     *
     * @return Collection<string, list<string>> kunci: desa_kelurahan_id
     */
    private function petaDuta(): Collection
    {
        return $this->kueriDuta(['desa_kelurahan_id', 'nama_lengkap'])
            ->get()
            ->groupBy('desa_kelurahan_id')
            ->map(fn (Collection $duta) => $duta->pluck('nama_lengkap')
                ->map(fn ($nama) => trim((string) $nama))
                ->filter(fn (string $nama) => $nama !== '')
                ->sortBy(fn (string $nama) => Str::lower($nama))
                ->values()
                ->all());
    }

    /**
     * Peta id desa => rincian satu baris per duta untuk tab Rekap Duta.
     *
     * Nama, bank, dan nomor rekening diambil dalam satu kueri dan diurut dengan aturan yang
     * sama persis dengan petaDuta(), sehingga count(rincian) sebuah desa selalu sama dengan
     * jumlah_duta pada baris desanya. Nomor rekening sengaja tetap string: sebagian bank
     * memakai nomor berawal nol yang hilang kalau diubah jadi angka.
     *
     * Kueri ini hanya dijalankan tab Rekap Duta; tab kecamatan/desa tidak pernah menyentuh
     * kolom rekening.
     *
     * `id` duta ikut diambil supaya tiap baris tab ini bisa disunting langsung dari layar.
     * Kunci itu tidak pernah masuk berkas: kolom ekspor ditetapkan KolomLaporanApmo::kolomDuta()
     * dan EksporRekapWilayah hanya membaca kunci yang terdaftar di sana.
     *
     * @return Collection<string, list<array{id: string, nama: string, bank: string, rekening: string}>>
     */
    public function petaDutaRinci(): Collection
    {
        if ($this->petaDutaRinciTersimpan !== null) {
            return $this->petaDutaRinciTersimpan;
        }

        return $this->petaDutaRinciTersimpan = $this
            ->kueriDuta(['id', 'desa_kelurahan_id', 'nama_lengkap', 'nama_bank', 'nomor_rekening'])
            ->get()
            // Nama kosong membuat baris tanpa identitas; sama seperti petaDuta(), dutanya tidak
            // dihitung sehingga kedua peta tetap sepakat tentang jumlah duta sebuah desa.
            ->filter(fn (DutaOlahraga $duta) => trim((string) $duta->nama_lengkap) !== '')
            ->sortBy(fn (DutaOlahraga $duta) => Str::lower(trim((string) $duta->nama_lengkap)))
            ->groupBy('desa_kelurahan_id')
            ->map(fn (Collection $duta) => $duta
                ->map(fn (DutaOlahraga $model) => [
                    'id' => (string) $model->id,
                    'nama' => trim((string) $model->nama_lengkap),
                    'bank' => trim((string) $model->nama_bank),
                    'rekening' => trim((string) $model->nomor_rekening),
                ])
                ->values()
                ->all());
    }

    /**
     * Baris rekap per desa/kelurahan.
     *
     * `kecamatan_id` dan `jenis` ikut dikeluarkan karena blok rincian kecamatan harus
     * memisahkan desa bernama kembar antar kecamatan, dan label "Desa"/"Kelurahan" dibutuhkan
     * permukaan ekspor. Sisi mobile hanya memakai kunci lama sehingga tambahan ini tidak
     * mengubah tampilannya. `duta` berisi nama yang sudah terurut abjad dan hanya berupa
     * string — objek model duta tidak pernah disimpan di hasil rekap.
     *
     * @param  Collection<int,DesaKelurahan>  $semuaDesa
     * @param  Collection<string,mixed>  $agregat
     * @param  Collection<string,list<string>>  $petaDuta
     * @return list<array<string, mixed>>
     */
    private function rekapDesa(Collection $semuaDesa, Collection $agregat, Collection $petaDuta): array
    {
        return $semuaDesa->map(function (DesaKelurahan $desa) use ($agregat, $petaDuta) {
            $kecamatan = $desa->kecamatan?->nama_kecamatan ?? '';
            $data = $agregat->get(self::kunci($kecamatan).'|'.self::kunci($desa->nama_desa_kelurahan));

            return [
                'id' => $desa->id,
                'kecamatan_id' => $desa->kecamatan_id,
                'nama' => $desa->nama_desa_kelurahan,
                'wilayah' => $kecamatan,
                'jenis' => $desa->jenis,
                'total' => (int) ($data->total ?? 0),
                'terakhir' => $this->tanggal($data->terakhir ?? null),
                'duta' => $petaDuta->get($desa->id, []),
                // Jumlah nama, bukan objek duta: cukup untuk rekap dan tidak membawa PII.
                'jumlah_duta' => count($petaDuta->get($desa->id, [])),
            ];
        })->all();
    }

    private function rekapKecamatan(Collection $semuaKecamatan, Collection $agregat, array $rekapDesa): array
    {
        $desaTerisi = collect($rekapDesa)
            ->where('total', '>', 0)
            ->countBy(fn ($baris) => self::kunci($baris['wilayah']));

        return $semuaKecamatan->map(function (Kecamatan $kecamatan) use ($agregat, $desaTerisi) {
            $kunci = self::kunci($kecamatan->nama_kecamatan);
            $data = $agregat->get($kunci);

            return [
                'id' => $kecamatan->id,
                'nama' => $kecamatan->nama_kecamatan,
                'wilayah' => null,
                'jumlah_desa' => (int) $kecamatan->desa_kelurahan_count,
                'desa_terisi' => (int) ($desaTerisi[$kunci] ?? 0),
                'total' => (int) ($data->total ?? 0),
                'terakhir' => $this->tanggal($data->terakhir ?? null),
            ];
        })->all();
    }

    /**
     * Kunci pembanding nama wilayah: huruf kecil tanpa spasi tepi.
     *
     * Kolom `kecamatan` dan `desa` pada kormi_angket_apmo adalah teks bebas tanpa foreign key,
     * jadi penghubung satu-satunya antara isian dan data master adalah nama yang disamakan
     * perlahan. Method ini dipakai bersama oleh agregat rekap, filter daftar isian, dan ekspor
     * Excel; bila salah satu pihak memakai normalisasi lain, angka "Jumlah Isian" tidak lagi
     * sama dengan jumlah baris daftar.
     */
    public static function kunci(?string $nama): string
    {
        return Str::lower(trim((string) $nama));
    }

    /**
     * Cari tahu kecamatan master dari id-nya. Id asing atau kosong menghasilkan null, bukan
     * exception, supaya tautan lama tidak menjatuhkan halaman.
     *
     * @return array{id: string, nama: string, kunci: string}|null
     */
    public function kecamatanDipilih(?string $kecamatanId): ?array
    {
        if (! $kecamatanId) {
            return null;
        }

        $kecamatan = Kecamatan::query()->find($kecamatanId, ['id', 'nama_kecamatan']);

        if (! $kecamatan) {
            return null;
        }

        return [
            'id' => $kecamatan->id,
            'nama' => $kecamatan->nama_kecamatan,
            'kunci' => self::kunci($kecamatan->nama_kecamatan),
        ];
    }

    /**
     * Pasangan (kecamatan, desa) yang dipakai untuk membuka daftar isian.
     *
     * Desa wajib benar-benar anak kecamatan yang dikirim (where kecamatan_id): karena ada desa
     * bernama sama di kecamatan berbeda, id desa saja tidak cukup dan pasangan yang tidak
     * cocok harus menghasilkan null.
     *
     * @return array{kecamatan_id: string, desa_id: string, kecamatan: string, desa: string,
     *               jenis: string|null, kunci_kecamatan: string, kunci_desa: string}|null
     */
    public function pasanganWilayah(?string $kecamatanId, ?string $desaId): ?array
    {
        if (! $kecamatanId || ! $desaId) {
            return null;
        }

        $desa = DesaKelurahan::with('kecamatan:id,nama_kecamatan')
            ->whereKey($desaId)
            ->where('kecamatan_id', $kecamatanId)
            ->first(['id', 'kecamatan_id', 'nama_desa_kelurahan', 'jenis']);

        if (! $desa || ! $desa->kecamatan) {
            return null;
        }

        return [
            'kecamatan_id' => (string) $desa->kecamatan_id,
            'desa_id' => (string) $desa->id,
            'kecamatan' => $desa->kecamatan->nama_kecamatan,
            'desa' => $desa->nama_desa_kelurahan,
            'jenis' => $desa->jenis,
            'kunci_kecamatan' => self::kunci($desa->kecamatan->nama_kecamatan),
            'kunci_desa' => self::kunci($desa->nama_desa_kelurahan),
        ];
    }

    /**
     * Kunci pasangan wilayah dari satu baris rekap desa.
     *
     * Baris rekap desa sudah menyimpan nama kecamatan dan nama desa persis seperti yang dipakai
     * menghitung "Jumlah Isian", sehingga membuka daftar isian dari baris yang sama memakai kunci
     * yang sama pula. Inilah yang membuat jumlah baris daftar selalu sama dengan angka di selnya.
     *
     * @param  array<string, mixed>  $desa
     * @return array{kecamatan: string, desa: string, kunci_kecamatan: string, kunci_desa: string}
     */
    public function wilayahDariDesa(array $desa): array
    {
        return [
            'kecamatan' => (string) ($desa['wilayah'] ?? ''),
            'desa' => (string) ($desa['nama'] ?? ''),
            'kunci_kecamatan' => self::kunci($desa['wilayah'] ?? null),
            'kunci_desa' => self::kunci($desa['nama'] ?? null),
        ];
    }

    /**
     * Kueri isian untuk satu pasangan wilayah, memakai normalisasi kunci yang sama dengan
     * agregat rekap. Inilah yang membuat jumlah baris daftar == angka "Jumlah Isian".
     */
    public function kueriIsian(string $kunciKecamatan, string $kunciDesa): Builder
    {
        return AngketApmo::query()
            ->whereRaw('LOWER(TRIM(kecamatan)) = ?', [$kunciKecamatan])
            ->whereRaw('LOWER(TRIM(desa)) = ?', [$kunciDesa]);
    }

    /**
     * Daftar isian yang tampil di blok rincian: jumlah total + baris sudah berlabel.
     *
     * Urutan terbaru dulu, sama dengan kolom "Terakhir Isian" pada rekap.
     *
     * @param  array{kecamatan: string, desa: string, kunci_kecamatan: string, kunci_desa: string}  $wilayah
     * @return array{total: int, baris: list<array<string, mixed>>}
     */
    public function daftarIsian(array $wilayah, int $batas = self::BATAS_ISIAN): array
    {
        $kueri = $this->kueriIsian($wilayah['kunci_kecamatan'], $wilayah['kunci_desa']);

        // `count()` dan daftar baris wajib memakai predikat yang sama persis, jadi kueri di-clone
        // sebelum diberi urutan + batas. (Eloquent Builder tidak punya method copy(); clone
        // memanggil __clone() miliknya sendiri dan hanya menyalin query dasarnya.)
        $baris = (clone $kueri)
            ->orderByDesc('dibuat_pada')
            ->orderByDesc('id')
            ->limit(max(1, $batas))
            ->get()
            ->map(fn (AngketApmo $isian) => ['id' => (string) $isian->id] + KolomLaporanApmo::isian($isian))
            ->all();

        return ['total' => (int) $kueri->count(), 'baris' => $baris];
    }

    /**
     * Tulis semua isian satu desa ke berkas ekspor, per angkatan, tanpa memuat seluruh tabel
     * ke memori. Urutan id dijaga sama dengan daftar di layar.
     *
     * @param  array{kunci_kecamatan: string, kunci_desa: string}  $wilayah
     * @param  callable(array<string, mixed>, int): void  $setelahBaris
     */
    public function eachIsian(array $wilayah, callable $setelahBaris, int $ukuran = self::UKURAN_ANGKATAN): int
    {
        $daftarId = $this->kueriIsian($wilayah['kunci_kecamatan'], $wilayah['kunci_desa'])
            ->orderByDesc('dibuat_pada')
            ->orderByDesc('id')
            ->pluck('id');

        $nomor = 0;

        foreach ($daftarId->chunk(max(1, $ukuran)) as $angkatan) {
            $isi = AngketApmo::query()
                ->whereIn('id', $angkatan)
                ->get()
                ->keyBy('id');

            foreach ($angkatan as $id) {
                $isian = $isi->get($id);

                if ($isian) {
                    $setelahBaris(KolomLaporanApmo::isian($isian), ++$nomor);
                }
            }
        }

        return $nomor;
    }

    private function tanggal($nilai): ?string
    {
        if (! $nilai) {
            return null;
        }

        return Carbon::parse($nilai)->timezone('Asia/Jakarta')->locale('id')->isoFormat('D MMM Y, HH:mm');
    }
}
