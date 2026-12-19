<?php

namespace App\Support;

use App\Models\Kormi\AngketApmo;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Definisi kolom laporan wilayah APMO untuk empat level: rekap kecamatan, rekap desa/kelurahan,
 * rekap duta per orang, dan daftar isian survei.
 *
 * Kelas ini sengaja dipakai bersama oleh tabel di layar dan berkas .xlsx. Kedua permukaan
 * membaca KOLOM_* dan baris*() dari sini, sehingga judul, urutan, lebar, tipe sel, dan label
 * status tidak pernah ditentukan di dua tempat.
 *
 * Tabel layar boleh menampilkan bentuk yang lebih ringkas daripada berkas: kolom `jenis`
 * digambar sebagai lencana di samping nama (bukan kolom tersendiri), dan kolom `duta` pada tab
 * desa dirangkum per sel (maksimal dua nama + lencana "+N"). Karena itu "kolom di layar" bukan
 * salinan satu-satu header Excel; yang dijamin sama adalah nilai dan urutan datanya.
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
            ['kunci' => 'duta', 'label' => 'Duta Olahraga', 'tipe' => 'teks', 'lebar' => 30],
            ['kunci' => 'total', 'label' => 'Jumlah Isian', 'tipe' => 'angka', 'lebar' => 14],
            ['kunci' => 'terakhir', 'label' => 'Terakhir Isian', 'tipe' => 'teks', 'lebar' => 18],
            ['kunci' => 'status', 'label' => 'Status', 'tipe' => 'teks', 'lebar' => 14],
        ];
    }

    /**
     * Kolom tab "Rekap Duta": satu baris per duta, lengkap dengan bank dan nomor rekening.
     *
     * Nomor rekening berekor "teks", bukan "angka": sebagian bank memakai nomor berawal nol,
     * dan BinderNilaiEkspor menulis string apa adanya sehingga nol-nya tidak hilang di Excel.
     *
     * @return list<array<string, mixed>>
     */
    public static function kolomDuta(): array
    {
        return [
            ['kunci' => 'nama', 'label' => 'Desa / Kelurahan', 'tipe' => 'teks', 'lebar' => 26],
            ['kunci' => 'jenis', 'label' => 'Jenis', 'tipe' => 'teks', 'lebar' => 12],
            ['kunci' => 'wilayah', 'label' => 'Kecamatan', 'tipe' => 'teks', 'lebar' => 26],
            ['kunci' => 'duta', 'label' => 'Duta Olahraga', 'tipe' => 'teks', 'lebar' => 28],
            ['kunci' => 'nama_bank', 'label' => 'Bank', 'tipe' => 'teks', 'lebar' => 18],
            ['kunci' => 'nomor_rekening', 'label' => 'No Rekening', 'tipe' => 'teks', 'lebar' => 22],
            ['kunci' => 'jumlah_duta', 'label' => 'Jumlah Duta', 'tipe' => 'angka', 'lebar' => 13],
            ['kunci' => 'status', 'label' => 'Status', 'tipe' => 'teks', 'lebar' => 16],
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
            // Sel kosong (bukan "—") supaya kolom bisa disaring di Excel; di layar tanda kosong
            // digambar tersendiri oleh view.
            'duta' => implode('; ', array_map('strval', is_array($item['duta'] ?? null) ? $item['duta'] : [])),
            'total' => (int) ($item['total'] ?? 0),
            'terakhir' => (string) ($item['terakhir'] ?? ''),
            'status' => self::status((int) ($item['total'] ?? 0)),
        ];
    }

    /**
     * Baris tab "Rekap Duta" dan berkas Excel-nya: satu baris per duta.
     *
     * Desa dengan lebih dari satu duta menghasilkan beberapa baris dengan desa yang berulang,
     * supaya bank dan rekening tidak pernah digabung dalam satu sel yang tidak jelas pasangannya.
     * Desa tanpa duta tetap dapat satu baris kosong supaya saringan "tanpa duta" masih bisa
     * diekspor dan dicari di Excel.
     *
     * `duta_id` dipakai layar untuk menyunting nama/bank/rekening baris itu langsung; berkas
     * ekspor tidak pernah membacanya karena kunci itu tidak ada di kolomDuta(). Baris tanpa duta
     * mendapat duta_id kosong supaya selnya tetap tampil "—" dan tidak bisa diklik.
     *
     * @param  list<array<string, mixed>>  $desa  baris rekap desa hasil penyaringan tab duta
     * @param  Collection<string, list<array{id: string, nama: string, bank: string, rekening: string}>>  $petaRinci
     * @return list<array<string, mixed>>
     */
    public static function barisDuta(array $desa, Collection $petaRinci): array
    {
        $baris = [];

        foreach ($desa as $item) {
            $desaId = (string) ($item['id'] ?? '');
            $namaDesa = (string) ($item['nama'] ?? '');
            $jumlahDuta = (int) ($item['jumlah_duta'] ?? 0);

            $dasar = [
                'nama' => $namaDesa,
                'jenis' => self::labelJenis($item['jenis'] ?? null, $namaDesa),
                'wilayah' => (string) ($item['wilayah'] ?? ''),
                'jumlah_duta' => $jumlahDuta,
                'status' => self::statusDuta($jumlahDuta),
            ];

            $rinci = $petaRinci->get($item['id'] ?? null, []);

            if ($rinci === []) {
                $baris[] = $dasar + [
                    'duta' => '',
                    'nama_bank' => '',
                    'nomor_rekening' => '',
                    'duta_id' => '',
                    'kunci_baris' => $desaId.'-0',
                ];

                continue;
            }

            foreach (array_values($rinci) as $indeks => $duta) {
                $baris[] = $dasar + [
                    'duta' => $duta['nama'],
                    'nama_bank' => $duta['bank'],
                    'nomor_rekening' => $duta['rekening'],
                    'duta_id' => $duta['id'],
                    'kunci_baris' => $desaId.'-'.$indeks,
                ];
            }
        }

        return $baris;
    }

    /**
     * Label status tab Rekap Duta. Kata "1 duta" dan "Duta ganda (N)" dipakai lencana di layar
     * dan sel Status di berkas supaya kedua permukaan menyebut angka yang sama.
     */
    public static function statusDuta(int $jumlahDuta): string
    {
        return match (true) {
            $jumlahDuta === 0 => 'Tanpa duta',
            $jumlahDuta === 1 => '1 duta',
            default => 'Duta ganda ('.$jumlahDuta.')',
        };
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
