<?php

namespace App\Exports;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;

/**
 * Penentu tipe sel untuk seluruh berkas ekspor APMO.
 *
 * Binder bawaan PhpSpreadsheet menganggap teks yang diawali "=" sebagai RUMUS. Isian survei
 * adalah teks bebas yang diketik peserta, jadi nama seperti "=1+1" akan menjadi formula yang
 * dijalankan Excel saat berkas dibuka (formula injection). Di sini SEMUA string ditulis
 * eksplisit sebagai tipe teks, sehingga "=, +, -, @" hanya tampil sebagai huruf.
 *
 * Tanggal dikirim sebagai angka serial Excel, bukan teks, supaya kolom "Tanggal isi" tetap bisa
 * diurut dan disaring di Excel seperti berkas sebelumnya. Serialnya dihitung dari waktu
 * Asia/Jakarta — sama dengan yang tampil di layar dan dengan penulis .xlsx lama — karena
 * aplikasi berjalan pada APP_TIMEZONE=UTC.
 *
 * Angka murni (int/float) dan nilai lain diteruskan ke binder bawaan.
 */
class BinderNilaiEkspor extends DefaultValueBinder
{
    public function bindValue(Cell $cell, $value)
    {
        if ($value instanceof DateTimeInterface) {
            $waktu = DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('Asia/Jakarta'));

            $cell->setValueExplicit(Date::PHPToExcel($waktu), DataType::TYPE_NUMERIC);

            return true;
        }

        if (is_string($value)) {
            // Sama seperti penulis lama: buang karakter kontrol yang tidak sah di XML, lalu
            // simpan sebagai teks murni apa pun awalan karakternya.
            $teks = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', StringHelper::sanitizeUTF8($value)) ?? '';

            $cell->setValueExplicit($teks, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
