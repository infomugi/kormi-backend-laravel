<?php

namespace App\Exports;

use App\Models\Kormi\AngketApmo;
use App\Services\RekapSurveiApmoWilayah;
use App\Support\KolomLaporanApmo;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Daftar isian survei satu pasangan (kecamatan, desa/kelurahan) pada level 3.
 *
 * Sumbernya kueri Eloquent, bukan koleksi, sehingga baris dibaca per angkatan 200
 * (RekapSurveiApmoWilayah::UKURAN_ANGKATAN). Yang dibatasi chunk HANYA hidrasi baris dari
 * database: PhpSpreadsheet tetap menahan seluruh worksheet di memori sampai berkas ditulis, jadi
 * pemakaian memori TETAP naik mengikuti jumlah isian (terukur ±44 MB untuk 2.000 baris dan
 * ±169 MB untuk 20.000 baris pada 12 kolom). memory_limit produksi 256M, jadi ekspor satu desa
 * dengan puluhan ribu isian bisa melewati batas. Volume sekarang aman (isian per desa masih
 * puluhan), tetapi ini batas operasional yang perlu diingat bila data bertambah.
 * Kueri wajib sudah berurutan (dibuat_pada, id) — Eloquent::chunk() menolaknya bila tidak ada
 * orderBy.
 */
final class EksporIsianWilayah extends LembarEksporApmo implements FromQuery, WithCustomChunkSize, WithMapping
{
    /**
     * @param  Builder  $kueri  dari RekapSurveiApmoWilayah::kueriIsian(), sudah diurutkan
     * @param  list<array<string, mixed>>  $definisiKolom  hasil KolomLaporanApmo::kolomIsian()
     */
    public function __construct(
        private Builder $kueri,
        private array $definisiKolom,
        private string $judulLembar,
    ) {}

    public function query(): Builder
    {
        return $this->kueri;
    }

    public function chunkSize(): int
    {
        return RekapSurveiApmoWilayah::UKURAN_ANGKATAN;
    }

    /**
     * @param  AngketApmo  $isian
     * @return list<mixed>
     */
    public function map($isian): array
    {
        $baris = KolomLaporanApmo::isian($isian);

        return array_map(fn (array $kolom) => $baris[$kolom['kunci']] ?? null, $this->definisiKolom);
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
