<?php

namespace App\Support;

/**
 * Penulis berkas .xlsx minimal tanpa dependensi composer.
 *
 * Repository ini tidak punya PhpSpreadsheet/Openspout/Maatwebsite dan tidak boleh menambah
 * dependensi baru, sedangkan ekspor Excel harus berupa berkas .xlsx asli (bukan CSV berlabel
 * xlsx). OOXML pada dasarnya adalah arsip ZIP berisi beberapa berkas XML, jadi berkasnya
 * dirakit sendiri memakai ZipArchive + XMLWriter — keduanya ekstensi bawaan PHP dan `zip`
 * sudah ada di Dockerfile produksi.
 *
 * Alur: tiap lembar menulis barisnya ke berkas sementara, lalu workbook dirakit ke satu
 * berkas ZIP sementara dan disalin ke stream tujuan. Pemakaian memori tetap datar berapa pun
 * jumlah barisnya, dan `tulis()` bisa langsung dipakai sebagai callback StreamedResponse.
 *
 * Struktur minimal yang dianggap sah oleh Excel / LibreOffice / openpyxl:
 *   [Content_Types].xml, _rels/.rels, xl/workbook.xml, xl/_rels/workbook.xml.rels,
 *   xl/styles.xml, xl/worksheets/sheetN.xml
 *
 * Sel teks memakai inlineStr sehingga tidak perlu tabel sharedStrings sama sekali.
 */
final class PenulisXlsx
{
    public const TIPE_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var list<LembarKerjaXlsx> */
    private array $lembar = [];

    private bool $sudahDitulis = false;

    /**
     * Tambah satu lembar beserta definisi kolomnya.
     *
     * @param  list<array{label:string, tipe?:string, lebar?:float|int}>  $kolom
     */
    public function lembar(string $nama, array $kolom): LembarKerjaXlsx
    {
        if ($this->sudahDitulis) {
            throw new \LogicException('Berkas Excel sudah ditulis, lembar baru tidak bisa ditambahkan.');
        }

        $lembar = LembarKerjaXlsx::buat($nama, $kolom);
        $this->lembar[] = $lembar;

        return $lembar;
    }

    /** Nomor sheet terakhir, supaya pemanggil bisa menambah baris ke lembar tertentu. */
    public function jumlahLembar(): int
    {
        return count($this->lembar);
    }

    /**
     * Rakit arsip .xlsx dan tulis ke stream yang sudah terbuka (php://output, php://temp, dll).
     *
     * @param  resource  $stream
     */
    public function tulis($stream): void
    {
        $jalurZip = $this->arsipkan();
        $sumber = fopen($jalurZip, 'rb');

        if ($sumber === false) {
            @unlink($jalurZip);

            throw new \RuntimeException('Berkas Excel sementara tidak dapat dibaca untuk dikirim.');
        }

        try {
            stream_copy_to_stream($sumber, $stream);
        } finally {
            fclose($sumber);
            @unlink($jalurZip);
        }
    }

    /** Isi berkas .xlsx sebagai string. Dipakai test dan ekspor dataset kecil. */
    public function bytes(): string
    {
        $aliran = fopen('php://temp', 'w+b');

        if ($aliran === false) {
            throw new \RuntimeException('Memory stream untuk berkas Excel tidak dapat dibuka.');
        }

        try {
            $this->tulis($aliran);
            rewind($aliran);

            return (string) stream_get_contents($aliran);
        } finally {
            fclose($aliran);
        }
    }

    /**
     * Rakit arsip ZIP di berkas sementara dan kembalikan jalurnya. Pemanggil wajib
     * menghapusnya sendiri (method tulis() sudah melakukan itu).
     */
    public function arsipkan(): string
    {
        $this->sudahDitulis = true;

        $dir = sys_get_temp_dir() . '/kormi-xlsx-' . getmypid();

        if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Direktori sementara untuk ekspor Excel tidak dapat dibuat.');
        }

        $jalurZip = $dir . '/workbook-' . uniqid('', true) . '.xlsx';

        $zip = new \ZipArchive();

        if ($zip->open($jalurZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Arsip Excel sementara tidak dapat dibuat.');
        }

        try {
            $zip->addFromString('[Content_Types].xml', $this->isiTipeKonten());
            $zip->addFromString('_rels/.rels', $this->relsDokument());
            $zip->addFromString('docProps/core.xml', $this->propertiInti());
            $zip->addFromString('docProps/app.xml', $this->propertiAplikasi());
            $zip->addFromString('xl/workbook.xml', $this->bukuKerja());
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->relsBukuKerja());
            $zip->addFromString('xl/styles.xml', $this->gaya());

            foreach ($this->lembar as $indeks => $lembar) {
                $zip->addFile($lembar->jalurBerkas(), 'xl/worksheets/sheet' . ($indeks + 1) . '.xml');
            }
        } finally {
            $zip->close();
        }

        return $jalurZip;
    }

    /** Hapus seluruh berkas sementara milik lembar. Aman dipanggil berkali-kali. */
    public function bersihkan(): void
    {
        foreach ($this->lembar as $lembar) {
            $lembar->bersihkan();
        }

        $this->lembar = [];
    }

    public function __destruct()
    {
        $this->bersihkan();
    }

    private function isiTipeKonten(): string
    {
        $bagian = '';

        foreach ($this->lembar as $indeks => $lembar) {
            $bagian .= '<Override PartName="/xl/worksheets/sheet' . ($indeks + 1)
                . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $bagian
            . '</Types>';
    }

    private function relsDokument(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    /**
     * docProps/core.xml ditulis manual: XMLWriter akan menghilangkan prefiks namespace
     * yang justru dibutuhkan oleh reader OPC tertentu, dan isinya cuma beberapa string tetap.
     */
    private function propertiInti(): string
    {
        $judul = htmlspecialchars('Rekap Survei APMO per Wilayah', ENT_QUOTES | ENT_XML1, 'UTF-8');
        $pencipta = htmlspecialchars('KORMI Kabupaten Bandung', ENT_QUOTES | ENT_XML1, 'UTF-8');
        $waktu = gmdate('Y-m-d\\TH:i:s\\Z');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties'
            . ' xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:dcmitype="http://purl.org/dc/dcmitype/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . $judul . '</dc:title>'
            . '<dc:subject>Monitoring Survei APMO</dc:subject>'
            . '<dc:creator>' . $pencipta . '</dc:creator>'
            . '<cp:lastModifiedBy>' . $pencipta . '</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $waktu . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $waktu . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function propertiAplikasi(): string
    {
        $sheet = '';

        foreach ($this->lembar as $lembar) {
            $sheet .= '<vt:lpstr>'
                . htmlspecialchars($lembar->nama(), ENT_QUOTES | ENT_XML1, 'UTF-8')
                . '</vt:lpstr>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"'
            . ' xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>Microsoft Excel</Application>'
            . '<AppVersion>16.0300</AppVersion>'
            . '<DocSecurity>0</DocSecurity>'
            . '<ScaleCrop>false</ScaleCrop>'
            . '<Company>KORMI Kabupaten Bandung</Company>'
            . '<TitlesOfParts><vt:vector size="' . count($this->lembar) . '" baseType="lpstr">' . $sheet . '</vt:vector></TitlesOfParts>'
            . '<LinksUpToDate>false</LinksUpToDate>'
            . '<SharedDoc>false</SharedDoc>'
            . '<HyperlinksChanged>false</HyperlinksChanged>'
            . '<AppTitle>KORMI CMS</AppTitle>'
            . '</Properties>';
    }

    private function bukuKerja(): string
    {
        $lembar = '';

        foreach ($this->lembar as $indeks => $sheet) {
            $lembar .= '<sheet name="'
                . htmlspecialchars($sheet->nama(), ENT_QUOTES | ENT_XML1, 'UTF-8')
                . '" sheetId="' . ($indeks + 1) . '" r:id="rId' . ($indeks + 1) . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView activeTab="0"/></bookViews>'
            . '<sheets>' . ($lembar ?: '<sheet name="Sheet1" sheetId="1" r:id="rId1"/>') . '</sheets>'
            . '</workbook>';
    }

    private function relsBukuKerja(): string
    {
        $rels = '';
        $nomorStyles = count($this->lembar) + 1;

        foreach ($this->lembar as $indeks => $sheet) {
            $rels .= '<Relationship Id="rId' . ($indeks + 1)
                . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                . ' Target="worksheets/sheet' . ($indeks + 1) . '.xml"/>';
        }

        $rels .= '<Relationship Id="rId' . $nomorStyles
            . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
            . ' Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    /**
     * Tiga gaya sel yang dipakai LembarKerjaXlsx:
     *   s=0 bawaan, s=1 baris judul (tebal + latar abu), s=2 tanggal "d/m/yyyy h:mm".
     * fills minimal dua (none + gray125) dan cellStyleXfs minimal satu agar reader tidak
     * menolak arsipnya.
     */
    private function gaya(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="176" formatCode="d/m/yyyy h:mm"/></numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF1E293B"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border/></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="176" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/>'
            . '</styleSheet>';
    }
}
