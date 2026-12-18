<?php

namespace App\Http\Controllers\Backend\Apmo;

use App\Exports\EksporIsianWilayah;
use App\Exports\EksporRekapWilayah;
use App\Http\Controllers\Controller;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as TipeExcel;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Ekspor .xlsx laporan Monitoring Survei APMO per wilayah.
 *
 * Dipanggil dari tautan <a href> pada halaman admin, bukan dari aksi Livewire: respons aksi
 * Livewire membawa seluruh isi berkas dalam satu payload JSON ter-encode base64, sehingga
 * daftar isian yang besar langsung membebani memori. Berkas kini ditulis oleh
 * maatwebsite/excel (PhpSpreadsheet), lalu dikirim sebagai unduhan berkas.
 *
 * Level ekspor mengikuti apa yang sedang dibuka pengguna:
 *   kecamatan -> rekap seluruh kecamatan (memakai kata cari + urutan yang aktif)
 *   desa      -> rekap seluruh desa, atau desa milik satu kecamatan bila `kecamatan` dikirim
 *   duta      -> rekap duta per orang (nama + bank + nomor rekening), saringan status lewat
 *                `status_duta`
 *   isian     -> daftar isian survei satu pasangan (kecamatan, desa)
 *
 * Semua pemeriksaan parameter dan keberadaan wilayah tetap dilakukan SEBELUM berkas dibuat:
 * tautan basi harus membalas 404/422 biasa, bukan berkas setengah jadi.
 */
class ExportWilayahApmoController extends Controller
{
    public const TIPE_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const LEVEL = ['kecamatan', 'desa', 'duta', 'isian'];

    private const STATUS_DUTA = ['semua', 'tanpa', 'ganda'];

    public function __invoke(Request $request, RekapSurveiApmoWilayah $rekap): BinaryFileResponse
    {
        $param = $this->validasi($request);
        $level = $param['level'];
        $urut = $param['urut'];
        $arah = $param['arah'];
        $cari = $param['cari'];
        $kecamatan = $param['kecamatan'] ?: null;

        // Rekap hanya dibutuhkan tiga level pertama. Jumlah barisnya mengikuti data master
        // wilayah (31 kecamatan, 280 desa/kelurahan) sehingga boleh dimuat sekaligus.
        $data = in_array($level, ['kecamatan', 'desa', 'duta'], true) ? $rekap->rekap() : null;

        $wilayah = null;

        // Semua pemeriksaan wilayah dilakukan SEBELUM header dikirim: tautan basi harus
        // membalas 404 biasa, bukan berkas setengah jadi.
        if ($level === 'isian') {
            $wilayah = $rekap->pasanganWilayah($kecamatan, $param['desa'] ?: null);

            if ($wilayah === null) {
                abort(404, 'Desa/kelurahan itu tidak termasuk kecamatan tersebut. Muat ulang halaman lalu pilih ulang.');
            }
        } elseif ($kecamatan) {
            $pilihan = $rekap->kecamatanDipilih($kecamatan);

            if ($pilihan === null) {
                abort(404, 'Kecamatan itu tidak ada lagi di data master wilayah.');
            }

            $wilayah = ['kecamatan' => $pilihan['nama']];
        }

        $namaBerkas = $this->namaBerkas($level, $cari, $wilayah);
        $ekspor = $this->siapkanEkspor(
            $level, $rekap, $data, $cari, $urut, $arah, $kecamatan, $wilayah, $param['status_duta']
        );

        // deleteFileAfterSend(true) sudah dipasang oleh Excel::download(): berkas sementara di
        // storage/framework/cache/laravel-excel dihapus setelah dikirim ke browser.
        //
        // no-store: lembar isian memuat nama, usia, tinggi/berat responden dan lembar duta memuat
        // bank + nomor rekening — data pribadi yang tidak boleh tersimpan di cache bersama/proxy.
        //
        // setPrivate() dipanggil sesudahnya: response()->download() membuat BinaryFileResponse
        // dengan argumen $public = true, yang menambahkan direktif "public" dan membuang
        // "private" dari header. Tanpa ini hasilnya justru "no-store, public".
        $respons = Excel::download($ekspor, $namaBerkas, TipeExcel::XLSX, [
            'Content-Type' => self::TIPE_MIME,
            'Cache-Control' => 'no-store, private',
        ]);
        $respons->setPrivate();

        return $respons;
    }

    /**
     * Susun objek ekspor sesuai level. Kolom, judul lembar, dan sumber baris sama persis dengan
     * yang sebelumnya, hanya mesin penulisnya yang diganti.
     *
     * @param  array{kecamatan: list<array<string,mixed>>, desa: list<array<string,mixed>>, ringkasan: array}|null  $data
     * @param  array<string, mixed>|null  $wilayah
     */
    private function siapkanEkspor(
        string $level,
        RekapSurveiApmoWilayah $rekap,
        ?array $data,
        string $cari,
        string $urut,
        string $arah,
        ?string $kecamatanId,
        ?array $wilayah,
        string $statusDuta,
    ): EksporIsianWilayah|EksporRekapWilayah {
        if ($level === 'isian') {
            // Tanpa pluck semua id lebih dulu: FromQuery membaca per angkatan 200 baris.
            $kueri = $rekap->kueriIsian($wilayah['kunci_kecamatan'], $wilayah['kunci_desa'])
                ->orderByDesc('dibuat_pada')
                ->orderByDesc('id');

            return new EksporIsianWilayah($kueri, KolomLaporanApmo::kolomIsian(), 'Isian ' . $wilayah['desa']);
        }

        if ($level === 'desa') {
            $barisDesa = $kecamatanId && $data
                ? $rekap->desaPerKecamatan($data['desa'], $kecamatanId, $urut, $arah)
                : ($data ? $rekap->saringDanUrut($data['desa'], $cari, $urut, $arah) : []);

            return new EksporRekapWilayah(
                array_map([KolomLaporanApmo::class, 'desa'], $barisDesa),
                KolomLaporanApmo::kolomDesa(),
                $kecamatanId ? 'Desa ' . $wilayah['kecamatan'] : 'Desa Kelurahan',
            );
        }

        if ($level === 'duta') {
            // Baris digambar per duta, sama persis dengan tabel di layar: sumber saringan,
            // pengurutan, dan petanya dipakai bersama lewat service yang sama.
            $desaDuta = $rekap->desaRekapDuta($data['desa'] ?? [], $statusDuta, $cari, $urut, $arah);

            return new EksporRekapWilayah(
                KolomLaporanApmo::barisDuta($desaDuta, $rekap->petaDutaRinci()),
                KolomLaporanApmo::kolomDuta(),
                'Rekap Duta',
            );
        }

        $barisKecamatan = $data ? $rekap->saringDanUrut($data['kecamatan'], $cari, $urut, $arah) : [];

        return new EksporRekapWilayah(
            array_map([KolomLaporanApmo::class, 'kecamatan'], $barisKecamatan),
            KolomLaporanApmo::kolomKecamatan(),
            'Rekap Kecamatan',
        );
    }

    /**
     * Saring parameter lewat daftar nilai yang dikenal, lalu balas 422 dengan bahasa Indonesia
     * bila ada yang tidak masuk.
     *
     * Pemeriksaan ditulis manual (bukan $request->validate()) karena tautan ini dibuka lewat
     * anchor, bukan form: ValidationException akan melempar 302 kembali ke halaman asal, sehingga
     * alamat yang salah ketik tampak "tidak melakukan apa-apa". abort(422) menampilkan pesannya.
     *
     * Bentuk id wilayah tidak divalidasi sebagai uuid: id asing cukup dianggap tidak ada dan
     * ditangani pasanganWilayah()/kecamatanDipilih() menjadi 404 di pemanggil.
     *
     * @return array{level: string, urut: string, arah: string, cari: string, kecamatan: string, desa: string, status_duta: string}
     */
    private function validasi(Request $request): array
    {
        // `level` boleh kosong dan mengikuti tab yang sedang aktif, supaya tautan berbentuk
        // /export?tab=desa tetap menghasilkan berkas yang sama.
        $level = $this->teks($request, 'level') ?: $this->teks($request, 'tab', 'kecamatan');
        $this->salahSatu($level, self::LEVEL, 'Level ekspor Excel tersebut tidak dikenal.');

        $urut = $this->teks($request, 'urut', 'nama');
        $this->salahSatu($urut, ['nama', 'total'], 'Dasar pengurutan tersebut tidak dikenal.');

        $arah = $this->teks($request, 'arah', 'asc');
        $this->salahSatu($arah, ['asc', 'desc'], 'Arah pengurutan tersebut tidak dikenal.');

        $cari = $this->teks($request, 'cari');

        if (Str::length($cari) > 100) {
            $this->tolak('Kata pencarian terlalu panjang (maksimal 100 karakter).');
        }

        $kecamatan = $this->teks($request, 'kecamatan');
        $desa = $this->teks($request, 'desa');

        if ($level === 'isian' && ($kecamatan === '' || $desa === '')) {
            $this->tolak('Kecamatan dan desa/kelurahan wajib dipilih untuk mengekspor daftar isian survei.');
        }

        // Hanya bermakna untuk level duta; nilai asing ditolak, bukan diam-diam dianggap "semua",
        // supaya isi berkas tidak berubah tanpa diketahui pembuat tautannya.
        $statusDuta = $this->teks($request, 'status_duta', 'semua') ?: 'semua';
        $this->salahSatu($statusDuta, self::STATUS_DUTA, 'Saringan status duta tersebut tidak dikenal.');

        return [
            'level' => $level,
            'urut' => $urut,
            'arah' => $arah,
            'cari' => $cari,
            'kecamatan' => $kecamatan,
            'desa' => $desa,
            'status_duta' => $statusDuta,
        ];
    }

    private function teks(Request $request, string $nama, string $bawaan = ''): string
    {
        $nilai = $request->query($nama);

        return is_scalar($nilai) ? trim((string) $nilai) : $bawaan;
    }

    /** @param list<string> $boleh */
    private function salahSatu(string $nilai, array $boleh, string $pesan): void
    {
        if (! in_array($nilai, $boleh, true)) {
            $this->tolak($pesan);
        }
    }

    private function tolak(string $pesan): never
    {
        abort(Response::HTTP_UNPROCESSABLE_ENTITY, $pesan);
    }

    /**
     * Nama berkas deskriptif berbahasa Indonesia, mis.
     * rekap-wilayah-apmo-kecamatan-2026-12-05.xlsx. Kata pencarian ikut ditulis supaya
     * beberapa hasil unduhan tidak tertukar.
     */
    private function namaBerkas(string $level, string $cari, ?array $wilayah): string
    {
        $dasar = $level === 'isian'
            ? 'isian-survei-apmo'
            : 'rekap-wilayah-apmo';

        $bagian = [$dasar];

        if ($level === 'isian') {
            $bagian[] = Str::slug($wilayah['kecamatan'] ?? '') ?: 'kecamatan';
            $bagian[] = Str::slug($wilayah['desa'] ?? '') ?: 'desa';
        } else {
            $bagian[] = $level;

            if ($level === 'desa' && isset($wilayah['kecamatan'])) {
                $bagian[] = Str::slug($wilayah['kecamatan']) ?: 'kecamatan';
            }
        }

        if (trim($cari) !== '') {
            $bagian[] = 'cari-' . (Str::limit(Str::slug($cari), 30, '') ?: 'kata');
        }

        $bagian[] = now()->setTimezone('Asia/Jakarta')->format('Y-m-d');

        return implode('-', array_filter($bagian)) . '.xlsx';
    }
}
