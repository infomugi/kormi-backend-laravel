<?php

namespace App\Http\Controllers\Backend\Apmo;

use App\Http\Controllers\Controller;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use App\Support\PenulisXlsx;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ekspor .xlsx laporan Monitoring Survei APMO per wilayah.
 *
 * Dipanggil dari tautan <a href> pada halaman admin, bukan dari aksi Livewire: respons aksi
 * Livewire membawa seluruh isi berkas dalam satu payload JSON ter-encode base64, sehingga
 * daftar isian yang besar langsung membebani memori. Di sini berkas ditulis searah ke
 * php://output.
 *
 * Level ekspor mengikuti apa yang sedang dibuka pengguna:
 *   kecamatan -> rekap seluruh kecamatan (memakai kata cari + urutan yang aktif)
 *   desa      -> rekap seluruh desa, atau desa milik satu kecamatan bila `kecamatan` dikirim
 *   isian     -> daftar isian survei satu pasangan (kecamatan, desa)
 *
 * Berkas dibuat sendiri (ZipArchive + XMLWriter lewat App\Support\PenulisXlsx) karena repository
 * ini tidak punya PhpSpreadsheet/Openspout dan tidak boleh menambah dependensi composer.
 */
class ExportWilayahApmoController extends Controller
{
    private const LEVEL = ['kecamatan', 'desa', 'isian'];

    public function __invoke(Request $request, RekapSurveiApmoWilayah $rekap): StreamedResponse
    {
        $param = $this->validasi($request);
        $level = $param['level'];
        $urut = $param['urut'];
        $arah = $param['arah'];
        $cari = $param['cari'];
        $kecamatan = $param['kecamatan'] ?: null;

        // Rekap hanya dibutuhkan dua level pertama. Jumlah barisnya mengikuti data master
        // wilayah (31 kecamatan, 280 desa/kelurahan) sehingga boleh dimuat sekaligus.
        $data = in_array($level, ['kecamatan', 'desa'], true) ? $rekap->rekap() : null;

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

        return response()->stream(function () use ($level, $rekap, $data, $cari, $urut, $arah, $kecamatan, $wilayah): void {
            $penulis = new PenulisXlsx();
            $keluaran = fopen('php://output', 'wb');

            try {
                // Baris ditulis ke berkas sementara sambil query berjalan, arsipnya baru
                // disalin ke keluaran. Tidak ada tahap yang memegang seluruh dataset di memori.
                $this->isiLembar($level, $rekap, $data, $cari, $urut, $arah, $kecamatan, $wilayah, $penulis);

                if ($keluaran !== false) {
                    $penulis->tulis($keluaran);
                }
            } finally {
                if ($keluaran !== false) {
                    fclose($keluaran);
                }

                $penulis->bersihkan();
            }
        }, Response::HTTP_OK, [
            'Content-Type' => PenulisXlsx::TIPE_MIME,
            'Content-Disposition' => 'attachment; filename="' . $namaBerkas . '"',
            'Content-Transfer-Encoding' => 'binary',
        ]);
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
     * @return array{level: string, urut: string, arah: string, cari: string, kecamatan: string, desa: string}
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

        return [
            'level' => $level,
            'urut' => $urut,
            'arah' => $arah,
            'cari' => $cari,
            'kecamatan' => $kecamatan,
            'desa' => $desa,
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
     * Isi satu lembar Excel mengikuti level ekspor, memakai definisi kolom yang sama dengan
     * tabel di layar.
     *
     * @param  array{kecamatan: list<array<string,mixed>>, desa: list<array<string,mixed>>, ringkasan: array}|null  $data
     * @param  array<string, mixed>|null  $wilayah
     */
    private function isiLembar(
        string $level,
        RekapSurveiApmoWilayah $rekap,
        ?array $data,
        string $cari,
        string $urut,
        string $arah,
        ?string $kecamatanId,
        ?array $wilayah,
        PenulisXlsx $penulis,
    ): void {
        if ($level === 'isian') {
            $lembar = $penulis->lembar('Isian ' . $wilayah['desa'], KolomLaporanApmo::kolomIsian());

            // Diajukan per angkatan: satu desa boleh punya ratusan isian dan berkasnya tidak
            // boleh membangun seluruh XML di memori.
            $rekap->eachIsian($wilayah, fn (array $baris) => $lembar->baris($baris));

            return;
        }

        if ($level === 'desa') {
            $barisDesa = $kecamatanId && $data
                ? $rekap->desaPerKecamatan($data['desa'], $kecamatanId, $urut, $arah)
                : ($data ? $rekap->saringDanUrut($data['desa'], $cari, $urut, $arah) : []);

            $lembar = $penulis->lembar(
                $kecamatanId ? 'Desa ' . $wilayah['kecamatan'] : 'Desa Kelurahan',
                KolomLaporanApmo::kolomDesa(),
            );

            foreach ($barisDesa as $item) {
                $lembar->baris(KolomLaporanApmo::desa($item));
            }

            return;
        }

        $barisKecamatan = $data ? $rekap->saringDanUrut($data['kecamatan'], $cari, $urut, $arah) : [];
        $lembar = $penulis->lembar('Rekap Kecamatan', KolomLaporanApmo::kolomKecamatan());

        foreach ($barisKecamatan as $item) {
            $lembar->baris(KolomLaporanApmo::kecamatan($item));
        }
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
