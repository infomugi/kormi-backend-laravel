<?php

namespace App\Support;

use App\Models\Kormi\AngketApmo;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Definisi kolom laporan wilayah APMO untuk tiga level: rekap kecamatan, rekap desa/kelurahan,
 * dan daftar isian survei.
 *
 * Kelas ini sengaja dipakai bersama oleh tabel di layar dan berkas .xlsx. Selama kedua permukaan
 * membaca KOLOM_* dan baris*() dari sini, kolom yang terlihat di halaman selalu sama dengan
 * kolom yang terunduh, dan tidak ada dua tempat yang menentukan lebar, judul, atau label status.
 *
 * Tiap entri kolom:
 *   kunci  => index pada array hasil baris*()
 *   label  => judul kolom (juga dipakai sebagai baris kepala Excel)
 *   tipe   => teks | angka | tanggal, dipakai penulis .xlsx untuk tipe sel
 *   lebar  => lebar kolom Excel dalam karakter
 *   tampil => (opsional) false = tidak ikut dirender di tabel layar
 */
final class KolomLaporanApmo
{
    /** @return list<array<string, mixed>> */
    public static function kolomKecamatan(): array
    {
        return [
            ['kunci' => 'nama', 'label' => 'Kecamatan', 'tipe' => 'teks', 'lebar' => 26],
            ['kunci' => 'desa_terisi', 'label' => 'Desa Terisi', 'tipe' => 'angka', 'lebar' => 13],
            ['kunci' => 'jumlah_desa', 'label' => 'Total Desa', 'tipe' => 'angka', 'lebar' => 12],
            ['kunci' => 'cakupan', 'label' => 'Cakupan Desa (%)', 'tipe' => 'angka', 'lebar' => 17],
            ['kunci' => 'total', 'label' => 'Jumlah Isian', 'tipe' => 'angka', 'lebar' => 14],
            ['kunci' => 'terakhir', 'label' => 'Terakhir Isian', 'tipe' => 'teks', 'lebar' => 18],
            ['kunci' => 'status', 'label' => 'Status', 'tipe' => 'teks', 'lebar' => 14],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function kolomDesa(): array
    {
        return [
            ['kunci' => 'nama', 'label' => 'Desa / Kelurahan', 'tipe' => 'teks', 'lebar' => 26],
            ['kunci' => 'jenis', 'label' => 'Jenis', 'tipe' => 'teks', 'lebar' => 12],
            ['kunci' => 'wilayah', 'label' => 'Kecamatan', 'tipe' => 'teks', 'lebar' => 26],
            ['kunci' => 'total', 'label' => 'Jumlah Isian', 'tipe' => 'angka', 'lebar' => 14],
            ['kunci' => 'terakhir', 'label' => 'Terakhir Isian', 'tipe' => 'teks', 'lebar' => 18],
            ['kunci' => 'status', 'label' => 'Status', 'tipe' => 'teks', 'lebar' => 14],
        ];
    }

    /**
     * Dua belas kolom inti satu isian survei, mengikuti urutan pertanyaan angket.
     *
     * @return list<array<string, mixed>>
     */
    public static function kolomIsian(): array
    {
        return [
            ['kunci' => 'tanggal', 'label' => 'Tanggal isi', 'tipe' => 'tanggal', 'lebar' => 17],
            ['kunci' => 'nama_lengkap', 'label' => 'Nama lengkap', 'tipe' => 'teks', 'lebar' => 24],
            ['kunci' => 'jenis_kelamin', 'label' => 'L/P', 'tipe' => 'teks', 'lebar' => 7],
            ['kunci' => 'usia', 'label' => 'Usia', 'tipe' => 'angka', 'lebar' => 8],
            ['kunci' => 'pekerjaan', 'label' => 'Pekerjaan', 'tipe' => 'teks', 'lebar' => 22],
            ['kunci' => 'olahraga', 'label' => 'Melakukan olahraga', 'tipe' => 'teks', 'lebar' => 18],
            ['kunci' => 'cabang', 'label' => 'Cabang olahraga', 'tipe' => 'teks', 'lebar' => 20],
            ['kunci' => 'fasilitas', 'label' => 'Fasilitas olahraga', 'tipe' => 'teks', 'lebar' => 18],
            ['kunci' => 'tinggi_badan', 'label' => 'Tinggi badan (cm)', 'tipe' => 'angka', 'lebar' => 17],
            ['kunci' => 'berat_badan', 'label' => 'Berat badan (kg)', 'tipe' => 'angka', 'lebar' => 17],
            ['kunci' => 'imt', 'label' => 'IMT (kg/m²)', 'tipe' => 'angka', 'lebar' => 13],
            ['kunci' => 'kabupaten_kota', 'label' => 'Kabupaten/Kota', 'tipe' => 'teks', 'lebar' => 20],
        ];
    }

    /**
     * Baris rekap kecamatan. `terakhir` sudah berupa teks tanggal Indonesia dari service,
     * jadi kolomnya sengaja berekor teks agar berkas unduhan identik dengan yang dibaca di layar.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function kecamatan(array $item): array
    {
        $jumlahDesa = (int) ($item['jumlah_desa'] ?? 0);
        $desaTerisi = (int) ($item['desa_terisi'] ?? 0);

        return [
            'nama' => (string) ($item['nama'] ?? ''),
            'desa_terisi' => $desaTerisi,
            'jumlah_desa' => $jumlahDesa,
            'cakupan' => $jumlahDesa > 0 ? round($desaTerisi / $jumlahDesa * 100, 1) : null,
            'total' => (int) ($item['total'] ?? 0),
            'terakhir' => (string) ($item['terakhir'] ?? ''),
            'status' => self::status((int) ($item['total'] ?? 0)),
        ];
    }

    /**
     * Baris rekap desa/kelurahan.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function desa(array $item): array
    {
        return [
            'nama' => (string) ($item['nama'] ?? ''),
            'jenis' => self::labelJenis($item['jenis'] ?? null, (string) ($item['nama'] ?? '')),
            'wilayah' => (string) ($item['wilayah'] ?? ''),
            'total' => (int) ($item['total'] ?? 0),
            'terakhir' => (string) ($item['terakhir'] ?? ''),
            'status' => self::status((int) ($item['total'] ?? 0)),
        ];
    }

    /**
     * Satu isian angket diringkas menjadi dua belas kolom yang sama dengan tabel rincian.
     *
     * @return array<string, mixed>
     */
    public static function isian(AngketApmo $isian): array
    {
        $imt = LabelIsianApmo::imt($isian->tinggi_badan, $isian->berat_badan);

        return [
            'tanggal' => self::waktu($isian->dibuat_pada),
            'nama_lengkap' => (string) $isian->nama_lengkap,
            'jenis_kelamin' => LabelIsianApmo::jenisKelaminSingkat($isian->jenis_kelamin),
            'usia' => $isian->usia !== null ? (int) $isian->usia : null,
            'pekerjaan' => LabelIsianApmo::pekerjaan($isian->pekerjaan, $isian->pekerjaan_lainnya),
            'olahraga' => LabelIsianApmo::melakukanOlahraga($isian->melakukan_olahraga),
            'cabang' => LabelIsianApmo::cabangOlahraga($isian->cabang_olahraga, $isian->cabang_lainnya),
            'fasilitas' => LabelIsianApmo::fasilitasOlahraga($isian->fasilitas_olahraga),
            'tinggi_badan' => $isian->tinggi_badan !== null ? (int) $isian->tinggi_badan : null,
            'berat_badan' => $isian->berat_badan !== null ? (int) $isian->berat_badan : null,
            'imt' => $imt,
            'kabupaten_kota' => (string) ($isian->kabupaten_kota ?? ''),
        ];
    }

    /**
     * Tampilan satu nilai kolom untuk di layar.
     *
     * Nilai disimpan dalam bentuk paling berguna bagi berkas (objek waktu, angka murni), lalu
     * dirapikan di sini supaya tabel layar dan berkas ekspor membaca data yang sama tanpa masing-
     * masing pihak menyalin format tanggal atau desimal.
     */
    public static function tampil(string $kunci, mixed $nilai): string
    {
        if ($nilai === null || $nilai === '') {
            return LabelIsianApmo::TANDA_KOSONG;
        }

        return match ($kunci) {
            'tanggal' => self::waktu($nilai)?->timezone('Asia/Jakarta')->locale('id')->isoFormat('D MMM Y, HH:mm')
                ?? (string) $nilai,
            'usia' => number_format((int) $nilai) . ' th',
            'imt' => number_format((float) $nilai, 1, ',', '.'),
            'tinggi_badan', 'berat_badan' => number_format((int) $nilai),
            'cakupan' => number_format((float) $nilai, 1, ',', '.') . '%',
            default => (string) $nilai,
        };
    }

    /**
     * Nilai tanggal untuk penulis .xlsx: objek waktu supaya selnya benar-benar bertipe tanggal
     * (bisa disaring dan diurut di Excel), bukan teks hasil format.
     */
    private static function waktu(mixed $nilai): ?Carbon
    {
        if (! $nilai) {
            return null;
        }

        return $nilai instanceof Carbon ? $nilai : Carbon::parse($nilai);
    }

    /** Label status mengikuti istilah yang sudah dipakai tabel rekap. */
    public static function status(int $total): string
    {
        return $total === 0 ? 'Belum input' : 'Sudah input';
    }

    /**
     * Kolom `jenis` master desa kosong pada sebagian data lama. Untuk baris semacam itu
     * nama desa yang menentukan: "Kelurahan X" berarti kelurahan, selainnya "Desa".
     */
    public static function labelJenis(?string $jenis, string $nama = ''): string
    {
        $normal = Str::lower(trim((string) $jenis));

        return match ($normal) {
            'desa' => 'Desa',
            'kelurahan' => 'Kelurahan',
            default => self::tebakJenisDariNama($normal, $nama),
        };
    }

    private static function tebakJenisDariNama(string $jenis, string $nama): string
    {
        if ($jenis !== '') {
            return ucfirst($jenis);
        }

        return Str::startsWith(Str::lower(trim($nama)), 'kelurahan') ? 'Kelurahan' : 'Desa';
    }
}
