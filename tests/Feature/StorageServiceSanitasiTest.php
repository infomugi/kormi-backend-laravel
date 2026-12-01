<?php

namespace Tests\Feature;

use App\Services\StorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regresi B-1/M-1/F-3: sanitizer SVG memakai allowlist, ekstensi mengikuti isi berkas,
 * dan pesan penolakan menyebut format yang benar-benar diunggah.
 *
 * Semua test ini murni fungsi + disk fake; tidak ada objek bucket yang ditulis.
 */
class StorageServiceSanitasiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('minio');
    }

    /** Panggil method protected sanitasiSvg() seperti probe reviewer. */
    protected function sanitasi(string $svg): ?string
    {
        $metode = new \ReflectionMethod(app(StorageService::class), 'sanitasiSvg');
        $metode->setAccessible(true);

        return $metode->invoke(app(StorageService::class), $svg);
    }

    /**
     * Muatan yang pernah LOLOS dari sanitizer berbasis denylist (laporan B-1) beserta
     * penanda yang tidak boleh ada di hasilnya.
     */
    public static function muatanSvg(): array
    {
        return [
            'foreignObject huruf besar' => [
                '<svg xmlns="http://www.w3.org/2000/svg"><ForeignObject width="200" height="200"><div xmlns="http://www.w3.org/1999/xhtml"><iframe src="javascript:alert(1)"></iframe></div></ForeignObject></svg>',
                ['iframe', 'javascript:'],
            ],
            'ANIMATE huruf besar' => [
                '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/><ANIMATE attributeName="href" to="javascript:alert(1)"/></svg>',
                ['animate', 'javascript:'],
            ],
            'animate to javascript:' => [
                '<svg xmlns="http://www.w3.org/2000/svg"><a><rect width="10" height="10"/><animate attributeName="href" to="javascript:alert(1)"/></a></svg>',
                ['animate', 'javascript:'],
            ],
            'image src javascript:' => [
                '<svg xmlns="http://www.w3.org/2000/svg"><image src="javascript:alert(1)" width="10" height="10"/></svg>',
                ['javascript:'],
            ],
            'href dengan TAB di tengah protokol' => [
                '<svg xmlns="http://www.w3.org/2000/svg"><a href="java&#9;script:alert(1)"><rect width="10" height="10"/></a></svg>',
                ['javascript'],
            ],
            'STYLE @import' => [
                '<svg xmlns="http://www.w3.org/2000/svg"><STYLE>@import url(http://evil/x.css);</STYLE><rect width="10" height="10"/></svg>',
                ['@import', 'style'],
            ],
            'xml:base' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xml:base="https://evil.example/"><use href="x.svg#y"/><rect width="10" height="10"/></svg>',
                ['xml:base', 'evil.example'],
            ],
            'script + onload (regresi ronde 2)' => [
                '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script><rect width="10" height="10"/></svg>',
                ['script', 'onload'],
            ],
            'tautan http eksternal di href' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="https://evil.example/"><text>x</text></a></svg>',
                ['evil.example'],
            ],
        ];
    }

    /** @dataProvider muatanSvg */
    public function test_muatan_svg_berbahaya_dibuang_atau_berkas_ditolak(string $svg, array $penanda): void
    {
        $hasil = $this->sanitasi($svg);

        if ($hasil === null) {
            $this->addToAssertionCount(1);

            return;
        }

        foreach ($penanda as $penandaNama) {
            $this->assertStringNotContainsStringIgnoringCase(
                $penandaNama,
                $hasil,
                "Sanitasi masih menyisakan '{$penandaNama}' pada hasil: {$hasil}"
            );
        }

        // Tidak boleh ada satu pun atribut event handler yang tersisa.
        $this->assertDoesNotMatchRegularExpression('/\son\w+\s*=/i', $hasil);
    }

    /** DOCTYPE + entity eksternal (XXE) tetap ditolak seluruhnya. */
    public function test_doctype_xxe_tetap_ditolak(): void
    {
        $svg = '<!DOCTYPE svg [<!ENTITY x SYSTEM "http://evil/x">]><svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/>&x;</svg>';

        $this->assertNull($this->sanitasi($svg));
    }

    /** Logo wajar tidak boleh rusak: unsur dasar dan atribut geometri/fill bertahan. */
    public function test_logo_svg_wajar_tetap_utuh(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24">'
            . '<title>Logo</title><desc>Penjelasan</desc>'
            . '<defs><filter id="f"><feGaussianBlur stdDeviation="1"/></filter>'
            . '<linearGradient id="g"><stop offset="0" stop-color="#10b981"/><stop offset="1" stop-color="#0ea5e9"/></linearGradient></defs>'
            . '<g fill="url(#g)" filter="url(#f)" transform="translate(1 1)">'
            . '<path d="M4 12 L20 12" stroke="#10b981" stroke-width="3" fill="none"/>'
            . '<rect x="2" y="2" width="6" height="6" rx="1"/><circle cx="12" cy="12" r="4" fill="#0ea5e9"/>'
            . '<ellipse cx="8" cy="9" rx="3" ry="2"/><line x1="1" y1="1" x2="9" y2="9"/>'
            . '<polyline points="1,2 3,4 5,2"/><polygon points="0,0 4,0 4,4"/>'
            . '<text x="3" y="20" font-size="6">AB<tspan dx="1">CD</tspan></text>'
            . '<clipPath id="c"><rect width="4" height="4"/></clipPath><mask id="m"><rect width="4" height="4" fill="#fff"/></mask>'
            . '<use href="#c"/></g></svg>';

        $hasil = $this->sanitasi($svg);

        $this->assertNotNull($hasil, 'Logo normal tidak boleh ditolak seluruhnya.');
        foreach (['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'use',
            'clipPath', 'mask', 'linearGradient', 'stop', 'filter', 'feGaussianBlur', 'viewBox', 'stroke-width'] as $bagian) {
            $this->assertStringContainsString($bagian, $hasil, "Unsur/atribut '{$bagian}' hilang dari logo.");
        }
    }

    /** Data URI raster base64 boleh (dipakai <image> pada logo tanam), data: selain itu ditolak. */
    public function test_data_uri_hanya_raster_base64(): void
    {
        $raster = '<svg xmlns="http://www.w3.org/2000/svg"><image href="data:image/png;base64,iVBORw0KGgo=" width="4" height="4"/></svg>';
        $vektor = '<svg xmlns="http://www.w3.org/2000/svg"><image href="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4="/></svg>';
        $html = '<svg xmlns="http://www.w3.org/2000/svg"><image href="data:text/html;base64,PHNjcmlwdD4="/></svg>';

        $this->assertStringContainsString('data:image/png;base64', (string) $this->sanitasi($raster));
        $this->assertDoesNotMatchRegularExpression('/data:image\/svg/i', (string) $this->sanitasi($vektor));
        $this->assertDoesNotMatchRegularExpression('/data:text\/html/i', (string) $this->sanitasi($html));
    }

    /**
     * Jalur nyata: SVG berbahaya tidak pernah sampai ke bucket dalam bentuk aslinya.
     *
     * Dua hasil yang diterima: berkas DITOLAK (exception, tidak ada objek sama sekali),
     * atau objek tersimpan sudah disanitasi. Yang tidak boleh terjadi adalah muatan
     * payload bertahan utuh seperti sebelum ronde 3.
     */
    public function test_upload_svg_berbahaya_tidak_pernah_tersimpan_utuh(): void
    {
        $muatan = '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<ForeignObject width="200" height="200"><div xmlns="http://www.w3.org/1999/xhtml">'
            . '<iframe src="javascript:alert(1)"></iframe></div></ForeignObject>'
            . '<image src="javascript:alert(2)" width="9" height="9"/>'
            . '<script>alert(3)</script></svg>';

        $file = UploadedFile::fake()->createWithContent('logo.svg', $muatan);

        try {
            $path = app(StorageService::class)->uploadGambar($file, 'inorga/logo');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SVG', $e->getMessage());
            $this->assertSame([], Storage::disk('minio')->allFiles(), 'Berkas ditolak tapi objek tetap tertulis.');

            return;
        }

        $tersimpan = Storage::disk('minio')->get($path);
        foreach (['iframe', 'foreignobject', 'javascript:', '<script'] as $penanda) {
            $this->assertFalse(
                stripos($tersimpan, $penanda) !== false,
                "Muatan '{$penanda}' masih ada di objek tersimpan: {$tersimpan}"
            );
        }
    }

    /** SVG bersih tetap tersimpan sebagai .svg setelah sanitasi. */
    public function test_upload_svg_bersih_tersimpan(): void
    {
        $file = UploadedFile::fake()->createWithContent('logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#10b981"/></svg>');

        $path = app(StorageService::class)->uploadGambar($file, 'inorga/logo');

        $this->assertStringEndsWith('.svg', $path);
        Storage::disk('minio')->assertExists($path);

        $tersimpan = Storage::disk('minio')->get($path);
        $this->assertStringContainsString('<rect', $tersimpan);
        $this->assertDoesNotMatchRegularExpression('/<script|javascript:|foreignObject/i', $tersimpan);
    }

    /** M-1: ekstensi dibaca dari ISI berkas, bukan dari nama yang dikirim klien. */
    public function test_ekstensi_dari_file_memakai_isi_bukan_nama_klien(): void
    {
        Storage::fake('local');

        $pngDinamaiJpg = new UploadedFile(
            $this->buatPng(), 'dokumen.jpg', 'image/jpeg', null, true
        );

        $this->assertSame('PNG', app(StorageService::class)->ekstensiDariFile($pngDinamaiJpg));

        $pdf = UploadedFile::fake()->createWithContent('brosur.pdf', '%PDF-1.4 konten');
        $this->assertSame('PDF', app(StorageService::class)->ekstensiDariFile($pdf));
    }

    /** F-3: pesan penolakan menyebut ekstensi yang benar-benar diunggah. */
    public function test_pesan_penolakan_menyebut_ekstensi_sesuai(): void
    {
        $layanan = app(StorageService::class);

        $ppt = $layanan->pesanDokumenDitolak('application/octet-stream', 'ppt');
        $this->assertStringContainsString('.ppt', $ppt);
        $this->assertStringNotContainsString('rar', strtolower($ppt));

        $rar = $layanan->pesanDokumenDitolak('application/x-rar-compressed', 'rar');
        $this->assertStringContainsString('.rar', $rar);
        $this->assertStringContainsString('.zip', $rar);

        $lain = $layanan->pesanDokumenDitolak('text/plain', 'txt');
        $this->assertStringContainsString('.txt', $lain);
        $this->assertStringContainsString('PDF', $lain);

        // uploadBerkas() meneruskan ekstensi klien ke pesan penolakan.
        $file = UploadedFile::fake()->createWithContent('materi.ppt', str_repeat("\x00", 512));
        try {
            $layanan->uploadBerkas($file, 'unduhan');
            $this->fail('Dokumen tanpa format dikenal seharusnya ditolak.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ppt', strtolower($e->getMessage()));
            $this->assertStringNotContainsString('rar', strtolower($e->getMessage()));
        }
    }

    /** File string (snapshot browser) tidak boleh lagi memicu fatal error. */
    public function test_berkas_non_objek_ditolak_lewat_exception_bukan_fatal(): void
    {
        try {
            app(StorageService::class)->uploadGambar('https://example.test/tmp/logo.svg', 'inorga/logo');
            $this->fail('Nilai non-berkas seharusnya melempar InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak terbaca', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('minio')->allFiles());
    }

    protected function buatPng(): string
    {
        $jalur = tempnam(sys_get_temp_dir(), 'qa') . '.png';
        $im = imagecreatetruecolor(8, 8);
        imagefill($im, 0, 0, imagecolorallocate($im, 16, 185, 129));
        imagepng($im, $jalur);
        imagedestroy($im);

        return $jalur;
    }
}
