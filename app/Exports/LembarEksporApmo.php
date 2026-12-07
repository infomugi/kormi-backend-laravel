<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Kerangka satu lembar laporan APMO: baris kepala, nama sheet, lebar kolom, format tanggal,
 * dan tampilan baku (baris kepala tebal berlatar, panel atas dibekukan, penyaring otomatis).
 *
 * Semua definisi kolom tetap dibaca dari App\Support\KolomLaporanApmo supaya judul, urutan,
 * lebar, dan tipe sel di berkas tidak pernah berbeda dari tabel di layar. Kelas turunan hanya
 * menentukan sumber baris dan nama lembar.
 */
abstract class LembarEksporApmo extends BinderNilaiEkspor implements
    WithHeadings,
    WithTitle,
    WithColumnWidths,
    WithColumnFormatting,
    WithCustomValueBinder,
    WithEvents
{
    private const NAMA_TAK_BOLEH = ['\\', '/', '?', '*', '[', ']', ':'];

    private const BATAS_NAMA_LEMBAR = 31;

    private const FORMAT_TANGGAL = 'd/m/yyyy h:mm';

    /**
     * Definisi kolom lembar ini, persis seperti di layar.
     *
     * @return list<array<string, mixed>>
     */
    abstract protected function kolom(): array;

    /** Nama lembar sebelum dibersihkan (tanpa batas 31 karakter). */
    abstract protected function judul(): string;

    public function headings(): array
    {
        return array_map(fn (array $kolom) => (string) ($kolom['label'] ?? ''), $this->kolom());
    }

    public function title(): string
    {
        return self::namaLembar($this->judul());
    }

    public function columnWidths(): array
    {
        $lebar = [];

        foreach ($this->kolom() as $indeks => $kolom) {
            $lebar[Coordinate::stringFromColumnIndex($indeks + 1)] = (float) ($kolom['lebar'] ?? 15);
        }

        return $lebar;
    }

    public function columnFormats(): array
    {
        $format = [];

        foreach ($this->kolom() as $indeks => $kolom) {
            if (($kolom['tipe'] ?? 'teks') === 'tanggal') {
                $format[Coordinate::stringFromColumnIndex($indeks + 1)] = self::FORMAT_TANGGAL;
            }
        }

        return $format;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $kejadian): void {
                $lembar = $kejadian->sheet->getDelegate();
                $kolomTerakhir = Coordinate::stringFromColumnIndex(max(1, count($this->kolom())));
                $barisTerakhir = max(1, $lembar->getHighestRow());
                $rentang = 'A1:' . $kolomTerakhir . $barisTerakhir;

                $lembar->freezePane('A2');

                $kepala = $lembar->getStyle('A1:' . $kolomTerakhir . '1');
                $kepala->getFont()->setBold(true);
                $kepala->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setRGB('E2E8F0');
                $kepala->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

                $lembar->setAutoFilter($rentang);
            },
        ];
    }

    /**
     * Nama sheet yang diterima Excel: karakter terlarang diganti spasi, spasi berlebih
     * dirapikan, maksimal 31 karakter — sama dengan perilaku penulis .xlsx sebelumnya supaya
     * nama lembar pada berkas yang sudah diuji tidak berubah.
     */
    private static function namaLembar(string $nama): string
    {
        $bersih = str_replace(self::NAMA_TAK_BOLEH, ' ', $nama);
        $bersih = trim(preg_replace('/\s+/u', ' ', $bersih) ?? '');

        if ($bersih === '') {
            $bersih = 'Sheet';
        }

        return mb_substr($bersih, 0, self::BATAS_NAMA_LEMBAR);
    }
}
