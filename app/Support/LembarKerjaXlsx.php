<?php

namespace App\Support;

/**
 * Satu lembar kerja (sheet) di dalam berkas .xlsx.
 *
 * Kelas ini menulis baris langsung ke berkas sementara (XMLWriter -> openURI), bukan ke
 * memori, sehingga ekspor dengan ribuan baris tidak membuat pemakaian memori ikut naik.
 * Karena jumlah baris baru diketahui di akhir dan skema OOXML meminta elemen `dimension`
 * SEBELUM `sheetData`, barisnya dikumpulkan dulu di berkas sementara lalu dirakit menjadi
 * satu XML utuh pada akhir().
 *
 * Tipe sel diambil dari definisi kolom, bukan dari nilai per baris, jadi satu kolom selalu
 * konsisten angka / teks / tanggal.
 *
 * Batas yang dipakai Excel untuk nama sheet: 31 karakter dan tanpa ": \ / ? * [ ]".
 */
final class LembarKerjaXlsx
{
    private const NAMA_TAK_BOLEH = ['\\', '/', '?', '*', '[', ']', ':'];

    private const BATAS_NAMA = 31;

    private \XMLWriter $penulis;

    private string $nama;

    private int $nomorBaris = 1;

    /** Jumlah baris data yang sudah ditulis (tanpa baris judul). */
    private int $jumlahBaris = 0;

    private bool $sudahDiakhir = false;

    /**
     * @param  list<array{label:string, tipe?:string, lebar?:float|int}>  $kolom
     */
    private function __construct(
        string $nama,
        private array $kolom,
        private string $jalurSementara,
        private string $jalurAkhir,
    ) {
        $this->nama = self::namaSheet($nama);
        $this->penulis = new \XMLWriter();
        $this->penulis->openURI($jalurSementara);
        $this->penulis->setIndent(false);

        $this->tulisJudul();
    }

    /**
     * @param  list<array{label:string, tipe?:string, lebar?:float|int}>  $kolom
     */
    public static function buat(string $nama, array $kolom): self
    {
        $dir = sys_get_temp_dir() . '/kormi-xlsx-' . getmypid();

        if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Direktori sementara untuk ekspor Excel tidak dapat dibuat.');
        }

        return new self(
            $nama,
            $kolom,
            $dir . '/lembar-' . uniqid('', true) . '.raw',
            $dir . '/lembar-' . uniqid('', true) . '.xml',
        );
    }

    public function nama(): string
    {
        return $this->nama;
    }

    public function jumlahBaris(): int
    {
        return $this->jumlahBaris;
    }

    /**
     * Path berkas XML sheet yang sudah utuh. Memanggil method ini mengunci lembar:
     * baris tambahan sesudahnya ditolak.
     */
    public function jalurBerkas(): string
    {
        $this->akhir();

        return $this->jalurAkhir;
    }

    public function bersihkan(): void
    {
        unset($this->penulis);

        foreach ([$this->jalurSementara, $this->jalurAkhir] as $jalur) {
            if (is_file($jalur)) {
                @unlink($jalur);
            }
        }
    }

    /**
     * Menulis satu baris data. Nilai non-scalar diabaikan agar writer tidak pernah
     * melempar exception karena data sumber yang berubah bentuk.
     *
     * @param  array<array-key, mixed>  $nilai
     */
    public function baris(array $nilai): void
    {
        if ($this->sudahDiakhir) {
            throw new \LogicException('Lembar Excel sudah ditutup, baris tidak bisa ditambahkan lagi.');
        }

        $nilai = array_values($nilai);
        $this->nomorBaris++;
        $this->jumlahBaris++;

        $this->penulis->startElement('row');
        $this->penulis->writeAttribute('r', (string) $this->nomorBaris);

        foreach ($this->kolom as $indeks => $definisi) {
            $this->tulisSel(
                $this->refKolom($indeks + 1) . $this->nomorBaris,
                $nilai[$indeks] ?? null,
                $definisi['tipe'] ?? 'teks',
            );
        }

        $this->penulis->endElement();
        $this->penulis->flush();
    }

    /** Baris judul: teks tebal dengan isian latar, memakai gaya s=1 dari styles.xml. */
    private function tulisJudul(): void
    {
        $this->penulis->startElement('row');
        $this->penulis->writeAttribute('r', '1');
        $this->penulis->writeAttribute('s', '1');
        $this->penulis->writeAttribute('customFormat', '1');

        foreach ($this->kolom as $indeks => $definisi) {
            $ref = $this->refKolom($indeks + 1) . '1';
            $teks = (string) ($definisi['label'] ?? '');

            $this->penulis->startElement('c');
            $this->penulis->writeAttribute('r', $ref);
            $this->penulis->writeAttribute('s', '1');
            $this->penulis->writeAttribute('t', 'inlineStr');
            $this->penulis->startElement('is');
            $this->penulis->startElement('t');
            $this->penulis->writeAttribute('xml:space', 'preserve');
            $this->penulis->text($this->bersihkanTeks($teks));
            $this->penulis->endElement();
            $this->penulis->endElement();
            $this->penulis->endElement();
        }

        $this->penulis->endElement();
    }

    private function tulisSel(string $ref, mixed $nilai, string $tipe): void
    {
        $this->penulis->startElement('c');
        $this->penulis->writeAttribute('r', $ref);

        if ($nilai === null || $nilai === '' || (is_array($nilai) && ! $nilai)) {
            $this->penulis->endElement();

            return;
        }

        if ($tipe === 'angka') {
            $angka = $this->menjadiAngka($nilai);

            if ($angka !== null) {
                $this->penulis->writeElement('v', $angka);
                $this->penulis->endElement();

                return;
            }

            $nilai = (string) $nilai;
        }

        if ($tipe === 'tanggal') {
            $serial = $this->serialTanggal($nilai);

            if ($serial !== null) {
                $this->penulis->writeAttribute('s', '2');
                $this->penulis->writeElement('v', $serial);
                $this->penulis->endElement();

                return;
            }

            $nilai = (string) $nilai;
        }

        if (is_bool($nilai)) {
            $this->penulis->writeElement('v', $nilai ? '1' : '0');
            $this->penulis->endElement();

            return;
        }

        $teks = $this->bersihkanTeks((string) $nilai);

        if ($teks === '') {
            $this->penulis->endElement();

            return;
        }

        $this->penulis->writeAttribute('t', 'inlineStr');
        $this->penulis->startElement('is');
        $this->penulis->startElement('t');
        $this->penulis->writeAttribute('xml:space', 'preserve');
        $this->penulis->text($teks);
        $this->penulis->endElement();
        $this->penulis->endElement();
        $this->penulis->endElement();
    }

    /**
     * Rakit XML sheet final: prolog + dimension + pane beku + lebar kolom + baris
     * (dari berkas sementara) + autoFilter di baris judul.
     */
    private function akhir(): void
    {
        if ($this->sudahDiakhir) {
            return;
        }

        $this->sudahDiakhir = true;
        $this->penulis->flush();
        unset($this->penulis);

        $kolomTerakhir = $this->refKolom(max(1, count($this->kolom)));
        $barisTerakhir = max(1, $this->nomorBaris);
        $rentang = 'A1:' . $kolomTerakhir . $barisTerakhir;

        $akhir = new \XMLWriter();
        $akhir->openURI($this->jalurAkhir);
        $akhir->startDocument('1.0', 'UTF-8', 'yes');

        $akhir->startElement('worksheet');
        $akhir->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $akhir->writeElement('dimension', $rentang);

        $akhir->startElement('sheetViews');
        $akhir->startElement('sheetView');
        $akhir->writeAttribute('tabSelected', '1');
        $akhir->writeAttribute('workbookViewId', '0');
        $akhir->startElement('pane');
        $akhir->writeAttribute('ySplit', '1');
        $akhir->writeAttribute('topLeftCell', 'A2');
        $akhir->writeAttribute('activePane', 'bottomLeft');
        $akhir->writeAttribute('state', 'frozen');
        $akhir->endElement();
        $akhir->endElement();
        $akhir->endElement();

        $akhir->startElement('sheetFormatPr');
        $akhir->writeAttribute('defaultRowHeight', '15');
        $akhir->endElement();

        if ($this->kolom !== []) {
            $akhir->startElement('cols');

            foreach ($this->kolom as $indeks => $definisi) {
                $nomor = $indeks + 1;
                $akhir->startElement('col');
                $akhir->writeAttribute('min', (string) $nomor);
                $akhir->writeAttribute('max', (string) $nomor);
                $akhir->writeAttribute('width', (string) ($definisi['lebar'] ?? $this->lebarPerkiraan($definisi['label'] ?? '')));
                $akhir->writeAttribute('customWidth', '1');
                $akhir->endElement();
            }

            $akhir->endElement();
        }

        $akhir->startElement('sheetData');
        $akhir->flush();
        $akhir->writeRaw((string) file_get_contents($this->jalurSementara));
        $akhir->endElement();

        $akhir->startElement('autoFilter');
        $akhir->writeAttribute('ref', $rentang);
        $akhir->endElement();

        $akhir->endElement();
        $akhir->endDocument();
        $akhir->flush();
        unset($akhir);
    }

    /** Lebar kolom default: panjang judul, dijepit supaya tetap terbaca. */
    private function lebarPerkiraan(string $label): float
    {
        return round(min(40, max(11, mb_strlen($label) + 4)), 1);
    }

    /** 1 => A, 26 => Z, 27 => AA ... */
    private function refKolom(int $nomor): string
    {
        $huruf = '';

        while ($nomor > 0) {
            $sisa = ($nomor - 1) % 26;
            $huruf = chr(65 + $sisa) . $huruf;
            $nomor = intdiv($nomor - 1, 26);
        }

        return $huruf;
    }

    private function menjadiAngka(mixed $nilai): ?string
    {
        if (is_int($nilai)) {
            return (string) $nilai;
        }

        if (is_float($nilai)) {
            $teks = rtrim(rtrim(sprintf('%.6F', $nilai), '0'), '.');

            return $teks === '' || $teks === '-' ? '0' : $teks;
        }

        if (is_bool($nilai)) {
            return $nilai ? '1' : '0';
        }

        if (is_numeric($nilai)) {
            $teks = trim((string) $nilai);

            // Simpan bentuk integer apa adanya supaya bilangan bulat besar tidak kehilangan
            // presisi lewat casting ke float.
            return $this->menjadiAngka(preg_match('/^[+-]?\d+$/u', $teks) ? (int) $teks : (float) $teks);
        }

        return null;
    }

    /**
     * Angka serial tanggal Excel: hari sejak 1899-12-30. Jam menit detik dibaca sebagai
     * waktu Asia/Jakarta supaya yang tampil di sel sama dengan yang tampil di layar.
     */
    private function serialTanggal(mixed $nilai): ?string
    {
        if ($nilai instanceof \DateTimeInterface) {
            $waktu = \DateTimeImmutable::createFromInterface($nilai)
                ->setTimezone(new \DateTimeZone('Asia/Jakarta'));
        } else {
            $stempel = is_int($nilai) ? $nilai : strtotime(trim((string) $nilai));

            if ($stempel === false) {
                return null;
            }

            $waktu = (new \DateTimeImmutable('@' . $stempel))->setTimezone(new \DateTimeZone('Asia/Jakarta'));
        }

        $detikLokal = gmmktime(
            (int) $waktu->format('H'),
            (int) $waktu->format('i'),
            (int) $waktu->format('s'),
            (int) $waktu->format('n'),
            (int) $waktu->format('j'),
            (int) $waktu->format('Y'),
        );

        if ($detikLokal === false) {
            return null;
        }

        // 8 desimal = langkah 0,00086 detik, jadi jam:menit:detik tidak melenceng seperti
        // pembulatan 6 desimal (yang bisa menggeser detik hingga 43).
        return rtrim(rtrim(sprintf('%.8F', 25569 + ($detikLokal / 86400)), '0'), '.') ?: '0';
    }

    /** Buang karakter kontrol yang tidak sah di XML, rapikan nama sheet, dan potong panjang. */
    private function bersihkanTeks(string $teks): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $teks) ?? '';
    }

    public static function namaSheet(string $nama): string
    {
        $bersih = str_replace(self::NAMA_TAK_BOLEH, ' ', $nama);
        $bersih = trim(preg_replace('/\s+/u', ' ', $bersih) ?? '');

        if ($bersih === '') {
            $bersih = 'Sheet';
        }

        return mb_substr($bersih, 0, self::BATAS_NAMA);
    }
}
