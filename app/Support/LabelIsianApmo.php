<?php

namespace App\Support;

use App\Livewire\Mobile\Angket;

/**
 * Satu sumber kebenaran untuk label jawaban Survey APMO (jenis kelamin, pekerjaan, cabang,
 * fasilitas) dan perhitungan IMT.
 *
 * Sebelumnya pemetaan ini hidup sebagai method privat di
 * App\Http\Controllers\Mobile\LaporanApmoPdfController. Ekspor Excel wilayah membutuhkan
 * label yang sama; menyalinnya berarti dua permukaan bisa berubah berbeda arah (mis. satu
 * pihak menambah opsi baru lalu angkanya tampil berbeda antara laporan PDF dan spreadsheet).
 * Karena itu logikanya dipindah ke sini dan controller PDF tinggal mendelegasikan, sehingga
 * perilaku laporan PDF mobile tidak berubah sama sekali.
 *
 * Daftar opsi tetap milik App\Livewire\Mobile\Angket (koples dari sisi pengisian); kelas ini
 * hanya membaca konstanta itu dan menyediakannya untuk permukaan baca.
 */
final class LabelIsianApmo
{
    /** Nilai ENUM / kunci yang belum diketahui pengguna jawabannya. */
    public const TANDA_KOSONG = '—';

    /** Jenis kelamin -> label panjang, sama seperti laporan PDF per isian. */
    public const JENIS_KELAMIN = [
        'pria' => 'Laki-laki',
        'wanita' => 'Perempuan',
    ];

    /** Jenis kelamin -> inisial satu huruf untuk kolom "L/P" yang sempit. */
    public const JENIS_KELAMIN_SINGKAT = [
        'pria' => 'L',
        'wanita' => 'P',
    ];

    public static function jenisKelamin(?string $kunci): string
    {
        return self::JENIS_KELAMIN[$kunci ?? ''] ?? self::TANDA_KOSONG;
    }

    public static function jenisKelaminSingkat(?string $kunci): string
    {
        return self::JENIS_KELAMIN_SINGKAT[$kunci ?? ''] ?? self::TANDA_KOSONG;
    }

    /**
     * IMT (kg/m²) dari tinggi (cm) dan berat (kg). Salah satu ukuran kosong/0 -> null,
     * persis seperti perhitungan laporan PDF.
     */
    public static function imt(mixed $tinggiBadan, mixed $beratBadan): ?float
    {
        $tinggi = (int) $tinggiBadan;
        $berat = (int) $beratBadan;

        if ($tinggi <= 0 || $berat <= 0) {
            return null;
        }

        return round($berat / (($tinggi / 100) ** 2), 1);
    }

    /**
     * Kategori IMT menurut ambang yang dipakai laporan PDF: Kurang / Normal / Berlebih /
     * Obesitas.
     */
    public static function labelImt(?float $imt): ?string
    {
        if ($imt === null) {
            return null;
        }

        return match (true) {
            $imt < 18.5 => 'Kurang',
            $imt < 25 => 'Normal',
            $imt < 30 => 'Berlebih',
            default => 'Obesitas',
        };
    }

    /**
     * Kunci opsi -> label. Kunci "lainnya" memakai teks bebas bila ada, dan kunci yang tidak
     * lagi ada di daftar opsi ditampilkan manusiawi (bukan mentah underscore).
     */
    public static function labelOpsi(array $opsi, ?string $kunci, ?string $lainnya = null): string
    {
        if (! $kunci) {
            return self::TANDA_KOSONG;
        }

        if ($kunci === 'lainnya' && $lainnya) {
            return $lainnya;
        }

        return $opsi[$kunci] ?? ucfirst(str_replace('_', ' ', $kunci));
    }

    public static function pekerjaan(?string $kunci, ?string $lainnya = null): string
    {
        return self::labelOpsi(Angket::OPSI_PEKERJAAN, $kunci, $lainnya);
    }

    public static function cabangOlahraga(?string $kunci, ?string $lainnya = null): string
    {
        return self::labelOpsi(Angket::OPSI_CABANG, $kunci, $lainnya);
    }

    public static function fasilitasOlahraga(?string $kunci): string
    {
        return self::labelOpsi(Angket::OPSI_FASILITAS, $kunci);
    }

    /** Jawaban "melakukan olahraga" sebagai Ya / Tidak, bukan true / false. */
    public static function melakukanOlahraga(mixed $nilai): string
    {
        if ($nilai === null || $nilai === '') {
            return self::TANDA_KOSONG;
        }

        return $nilai ? 'Ya' : 'Tidak';
    }

    /**
     * Angka dengan satuan, tetap kosong (bukan "0 cm") bila datanya memang tidak diisi.
     */
    public static function angkaSatuan(mixed $nilai, string $satuan): string
    {
        $angka = (int) $nilai;

        return $angka > 0 ? $angka . ' ' . $satuan : self::TANDA_KOSONG;
    }

    /**
     * IMT dirangkai dengan kategorinya, mis. "24,6 (Normal)". Komanya mengikuti kebiasaan
     * angka Indonesia supaya sama dengan tampilan laporan.
     */
    public static function imtLabel(?float $imt): string
    {
        if ($imt === null) {
            return self::TANDA_KOSONG;
        }

        $angka = number_format($imt, 1, ',', '.');
        $kategori = self::labelImt($imt);

        return $kategori ? $angka . ' (' . $kategori . ')' : $angka;
    }
}
