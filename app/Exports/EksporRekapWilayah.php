<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;

/**
 * Lembar rekap level kecamatan atau desa/kelurahan (dataset kecil: 31 kecamatan dan 280 desa
 * dari data master wilayah). Barisnya sudah dihitung dan disaring oleh
 * App\Services\RekapSurveiApmoWilayah; kelas ini hanya memastikan urutan nilai mengikuti
 * definisi kolom.
 */
final class EksporRekapWilayah extends LembarEksporApmo implements FromCollection
{
    /**
     * @param  list<array<string, mixed>>  $baris  baris hasil KolomLaporanApmo::kecamatan()/desa()
     * @param  list<array<string, mixed>>  $definisiKolom  hasil KolomLaporanApmo::kolomKecamatan()/kolomDesa()
     */
    public function __construct(
        private array $baris,
        private array $definisiKolom,
        private string $judulLembar,
    ) {}

    public function collection(): Collection
    {
        $kunci = array_map(fn (array $kolom) => $kolom['kunci'], $this->definisiKolom);

        return collect($this->baris)
            ->map(fn (array $baris) => array_map(fn (string $nama) => $baris[$nama] ?? null, $kunci));
    }

    protected function kolom(): array
    {
        return $this->definisiKolom;
    }

    protected function judul(): string
    {
        return $this->judulLembar;
    }
}
