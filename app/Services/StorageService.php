<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class StorageService
{
    /**
     * Disk MinIO/S3 yang digunakan untuk semua upload.
     *
     * Nama disk dibaca dari config('filesystems.upload') (env STORAGE_UPLOAD_DISK)
     * dengan fallback 'minio', sehingga lingkungan tanpa variabel baru ini tetap
     * berperilaku persis seperti sebelumnya.
     *
     * Public karena pemanggil lain (mis. App\Http\Controllers\BerkasController dan
     * App\Livewire\Backend\Unduhan\UnduhanKelola) harus memakai resolusi disk yang
     * sama tanpa menyalin logika config-nya.
     */
    public function disk(): string
    {
        $disk = trim((string) config('filesystems.upload', 'minio'));

        return $disk !== '' ? $disk : 'minio';
    }

    /**
     * Cek apakah sebuah object benar-benar ada di disk upload.
     *
     * Beda dengan getTemporaryUrl(): URL bertanda tangan tetap tercetak untuk key yang
     * tidak ada sehingga browser hanya menampilkan 404. Pemanggil yang butuh memutuskan
     * "berkasnya ada atau tidak" (mis. tombol unduh) memakai metode ini.
     *
     * @param  string|null  $path
     * @return bool  false untuk path kosong, URL eksternal, atau saat pengecekan gagal.
     */
    public function exists(?string $path): bool
    {
        if (empty($path) || $this->isUrlEksternal($path)) {
            return false;
        }

        try {
            return Storage::disk($this->disk())->exists($path);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Pastikan disk tujuan benar-benar siap dipakai untuk menulis.
     *
     * Disk ber-driver "s3" yang key/secret/bucket/endpoint/region-nya kosong tidak
     * boleh dicoba tulis: SDK AWS akan mencari kredensial dari sumber lain (env,
     * profile, instance metadata) atau gagal secara senyap. Kami hentikan lebih awal
     * dengan pesan Indonesia yang jelas, bukan membiarkan upload "berhasil" lalu
     * object-nya tidak pernah ada di bucket.
     *
     * @throws \RuntimeException Jika disk tidak terdaftar atau konfigurasi S3 tidak lengkap.
     */
    protected function pastikanDiskSiapTulis(string $disk): void
    {
        $konfig = config("filesystems.disks.$disk");

        if (!is_array($konfig)) {
            throw new \RuntimeException(
                "Disk penyimpanan '$disk' tidak ditemukan. Periksa config/filesystems.php dan nilai STORAGE_UPLOAD_DISK di .env."
            );
        }

        // Hanya disk S3 yang punya kredensial eksternal; disk lokal diizinkan apa adanya.
        if (($konfig['driver'] ?? null) !== 's3') {
            return;
        }

        $kosong = [];
        foreach (['key', 'secret', 'bucket', 'endpoint', 'region'] as $butir) {
            $nilai = $konfig[$butir] ?? null;
            if ($nilai === null || (is_string($nilai) && trim($nilai) === '')) {
                $kosong[] = $butir;
            }
        }

        if ($kosong !== []) {
            throw new \RuntimeException(
                "Konfigurasi penyimpanan belum lengkap pada disk '$disk' (" . implode(', ', $kosong) . ' kosong). '
                . 'Isi MINIO_* atau AWS_* di .env, atau arahkan STORAGE_UPLOAD_DISK ke disk lain.'
            );
        }
    }

    /**
     * Tulis berkas ke disk upload dan gagal secara eksplisit bila penulisan tidak berhasil.
     *
     * Beberapa disk (mis. bawaan "s3") memakai throw=false sehingga put() hanya
     * mengembalikan false saat gagal. Hasilnya tetap diperiksa di sini supaya
     * kegagalan penyimpanan tidak pernah dianggap berhasil oleh pemanggil.
     *
     * @param  array  $opsi  Opsi Flysystem tambahan, mis. ['mimetype' => 'image/svg+xml'].
     * @throws \RuntimeException Jika berkas tidak berhasil ditulis.
     */
    protected function tulis(string $path, string $isi, array $opsi = []): void
    {
        $disk = $this->disk();

        $this->pastikanDiskSiapTulis($disk);

        try {
            $tersimpan = Storage::disk($disk)->put($path, $isi, $opsi + ['visibility' => 'private']);
        } catch (\Throwable $e) {
            // Rantai exception asli tetap tercatat di log untuk operator, tanpa
            // menampilkan detail internal (endpoint/bucket) pada pesan ke pengguna.
            throw new \RuntimeException(
                "Berkas gagal disimpan ke penyimpanan '$disk'. Hubungi administrator bila pesan ini muncul terus-menerus.",
                0,
                $e
            );
        }

        if ($tersimpan !== true) {
            throw new \RuntimeException(
                "Berkas tidak berhasil ditulis ke penyimpanan '$disk'. Hubungi administrator bila pesan ini muncul terus-menerus."
            );
        }
    }

    /**
     * Upload gambar ke MinIO dan kembalikan path file.
     * Mendukung TemporaryUploadedFile dari Livewire maupun UploadedFile biasa.
     * Dilengkapi validasi MIME asli, anti-shell, anti-backdoor, dan ekstensi whitelist.
     *
     * SVG ditangani lewat jalur sendiri (uploadSvg) karena getimagesize() tidak mengenal
     * SVG dan konten SVG adalah XML yang justru bisa memuat skrip — sanilasinya wajib.
     * ICO diterima untuk favicon: finfo mengembalikan image/vnd.microsoft.icon (kadang
     * image/x-icon) dan getimagesize() memberi IMAGETYPE_ICO.
     *
     * @param  TemporaryUploadedFile|UploadedFile  $file
     * @param  string  $folder  Folder tujuan (contoh: 'berita', 'galeri/foto')
     * @return string  Path file yang tersimpan di MinIO
     * @throws \InvalidArgumentException Jika file terdeteksi berbahaya atau bukan gambar valid.
     * @throws \RuntimeException Jika konfigurasi penyimpanan tidak lengkap atau penulisan gagal.
     */
    public function uploadGambar($file, string $folder = 'gambar'): string
    {
        $realPath = $file->getRealPath();
        if (!$realPath || !file_exists($realPath)) {
            throw new \InvalidArgumentException('Berkas tidak ditemukan atau gagal diunggah.');
        }

        // 1. Validasi MIME Type Asli (Magic Byte Inspection)
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($realPath);

        if ($mime === 'image/svg+xml' || $mime === 'image/svg+xml; charset=us-ascii') {
            return $this->uploadSvg($realPath, $folder);
        }

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            'image/vnd.microsoft.icon' => 'ico',
            'image/x-icon' => 'ico',
            'image/x-ico' => 'ico',
        ];

        if (!isset($allowedMimes[$mime])) {
            throw new \InvalidArgumentException('Format berkas gambar tidak valid atau tidak diizinkan. Hanya diperbolehkan JPG, PNG, WEBP, GIF, ICO, dan SVG.');
        }

        // 2. Pastikan struktur gambar benar-benar valid (bukan berkas rusak / header palsu)
        $infoGambar = @getimagesize($realPath);
        $tipeGambarValid = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF, IMAGETYPE_ICO];

        if ($infoGambar === false || !in_array($infoGambar[2] ?? null, $tipeGambarValid, true)) {
            throw new \InvalidArgumentException('Berkas gambar rusak atau strukturnya tidak valid.');
        }

        // 3. Anti-Shell / Anti-Backdoor Scanner (hanya tag eksekusi PHP yang berbahaya).
        // Pola seperti eval()/system()/<script>/<% %> sengaja tidak dipakai untuk gambar karena
        // data biner JPEG/PNG/WEBP yang terkompresi dapat memuat urutan byte acak yang menyerupai
        // pola tersebut sehingga foto normal ikut tertolak (false positive). Short-echo `<?=`
        // (3 byte) juga dibuang dengan alasan yang sama — urutan `3C 3F 3D` bisa muncul acak di
        // data JPEG ber-entropi tinggi. Tag `<?php` dan `__halt_compiler` tetap diblokir. Objek
        // disimpan private + nama UUID dan hanya diakses via signed URL, jadi tidak pernah
        // dieksekusi sebagai PHP; pola yang lolos bukan risiko eksekusi.
        $content = file_get_contents($realPath);
        if ($this->containsPhpPayload($content)) {
            throw new \InvalidArgumentException('Berkas ditolak karena mengandung pola kode berbahaya / skrip tidak sah.');
        }

        // 3. Sanitasi Ekstensi & Nama File (UUID acak murni, mencegah path traversal dan ekstensi ganda seperti shell.php.jpg)
        $ekstensi = $allowedMimes[$mime];
        $namaFile = Str::uuid() . '.' . $ekstensi;
        $path = trim($folder, '/') . '/' . $namaFile;

        $this->tulis($path, $content);

        return $path;
    }

    /**
     * Upload logo/ikon SVG setelah disanitasi; disimpan tetap sebagai SVG (tanpa raster).
     *
     * SVG adalah XML yang bisa dieksekusi browser ketika dibuka langsung, jadi jalur gambar
     * biasa (getimagesize) tidak berlaku dan isinya tidak boleh disimpan apa adanya. Yang
     * berbahaya dibuang; bila struktur tidak bisa diamankan, berkas ditolak dengan pesan
     * Indonesia alih-alih membiarkan HTTP 500.
     *
     * @param  string  $realPath  Path lokal berkas yang finfo-nya sudah image/svg+xml.
     * @throws \InvalidArgumentException Jika SVG tidak valid atau tidak bisa diamankan.
     * @throws \RuntimeException Jika penulisan ke penyimpanan gagal.
     */
    public function uploadSvg(string $realPath, string $folder = 'gambar'): string
    {
        $content = file_get_contents($realPath);

        if ($content === false || trim($content) === '') {
            throw new \InvalidArgumentException('Berkas SVG kosong atau gagal dibaca.');
        }

        $bersih = $this->sanitasiSvg($content);

        if ($bersih === null) {
            throw new \InvalidArgumentException(
                'Berkas SVG ditolak karena tidak valid atau tidak dapat diamankan (memuat definisi entity/DOCTYPE atau struktur yang tidak didukung).'
            );
        }

        $path = trim($folder, '/') . '/' . Str::uuid() . '.svg';

        $this->tulis($path, $bersih, ['mimetype' => 'image/svg+xml']);

        return $path;
    }

    /**
     * Buang semua mekanisme eksekusi/muat-dari-jauh di dalam SVG.
     *
     * DOCTYPE + entity eksternal (anti XXE) membuat berkas ditolak seluruhnya, sedangkan
     * <script>, <foreignObject>, atribut event handler on*, href javascript:/data:, dan
     * <style> berisi @import atau url(http...) dibuang dari pohon DOM.
     *
     * @return string|null  SVG hasil sanitasi, atau null bila tidak bisa diamankan.
     */
    protected function sanitasiSvg(string $content): ?string
    {
        libxml_use_internal_errors(true);

        $dokumen = new \DOMDocument();
        $dokumen->preserveWhiteSpace = true;
        $dokumen->formatOutput = false;

        // LIBXML_NONET mematikan resolusi jaringan; substitusi entity (LIBXML_NOENT)
        // sengaja TIDAK dipakai karena justru membuka jalan XXE.
        $termuat = @$dokumen->loadXML($content, LIBXML_NONET);

        libxml_clear_errors();

        if (!$termuat || $dokumen->documentElement === null) {
            return null;
        }

        // Logo tidak pernah butuh DOCTYPE/entity: tolak lebih awal.
        if ($dokumen->doctype !== null) {
            return null;
        }

        if (strcasecmp($dokumen->documentElement->localName, 'svg') !== 0) {
            return null;
        }

        $xPath = new \DOMXPath($dokumen);

        // 1. Unsur yang tidak pernah kami izinkan di dalam berkas SVG.
        foreach (['script', 'foreignObject', 'handler', 'animation', 'set'] as $namaUnsur) {
            $daftar = $xPath->query('//*[local-name()="' . $namaUnsur . '"]');
            if (!$daftar) {
                continue;
            }
            /** @var \DOMNode $simpul */
            foreach (iterator_to_array($daftar->getIterator()) as $simpul) {
                $simpul->parentNode?->removeChild($simpul);
            }
        }

        // 2. Atribut: buang event handler (on*) dan tautan berbahaya.
        $atributTerpilih = $xPath->query('//@*');
        /** @var \DOMAttr $atribut */
        foreach ($atributTerpilih ? iterator_to_array($atributTerpilih->getIterator()) : [] as $atribut) {
            $nama = strtolower($atribut->nodeName);
            $nilai = trim((string) $atribut->nodeValue);

            if (str_starts_with($nama, 'on')) {
                $atribut->parentNode?->removeAttributeNode($atribut);
                continue;
            }

            $tautan = in_array($nama, ['href', 'xlink:href'], true);
            $gaya = $nama === 'style';

            if (($tautan && $this->tautanBerbahaya($nilai)) || ($gaya && $this->gayaBerbahaya($nilai))) {
                $atribut->parentNode?->removeAttributeNode($atribut);
            }
        }

        // 3. Isi <style> ... </style> juga ikut diperiksa.
        $gayaUnsur = $xPath->query('//*[local-name()="style"]');
        /** @var \DOMNode $simpul */
        foreach ($gayaUnsur ? iterator_to_array($gayaUnsur->getIterator()) : [] as $simpul) {
            if ($this->gayaBerbahaya((string) $simpul->textContent)) {
                $simpul->parentNode?->removeChild($simpul);
            }
        }

        $hasil = $dokumen->saveXML();

        // Jaring pengaman terakhir: tidak boleh ada sisa tag skrip.
        if ($hasil === false || preg_match('/<\s*script|on(?:load|error|click|mouseover)\s*=/i', $hasil)) {
            return null;
        }

        return $hasil;
    }

    /**
     * Tautan di dalam SVG yang memuat skrip atau menunjuk keluar (protokol/protokol-relative).
     */
    protected function tautanBerbahaya(string $nilai): bool
    {
        $rendah = strtolower(trim($nilai));

        if ($rendah === '' || str_starts_with($rendah, '#')) {
            return false;
        }

        return (bool) preg_match('/^(javascript|data|vbscript|file|https?):/i', $rendah)
            || (bool) preg_match('#^//#i', $rendah);
    }

    /**
     * CSS di dalam SVG: @import, expression(), dan url(http|data|javascript) memuat konten luar.
     */
    protected function gayaBerbahaya(string $nilai): bool
    {
        return (bool) preg_match('/@import|expression\s*\(|url\s*\(\s*[\'"]?\s*(?:https?:|javascript:|data:)/i', $nilai);
    }

    /**
     * Upload berkas dokumen ke MinIO dan kembalikan path file.
     *
     * Ekstensi kunci selalu mengikuti format ASLI berkas, bukan sekadar MIME dari finfo:
     * libmagic melaporkan seluruh berkas OOXML (docx/xlsx/pptx) sebagai "application/zip",
     * sehingga tanpa pemeriksaan isi zip dokumen Word pernah tersimpan sebagai .zip dan
     * nama unduhannya di browser ikut salah.
     *
     * @param  TemporaryUploadedFile|UploadedFile  $file
     * @param  string  $folder  Folder tujuan (contoh: 'unduhan', 'dokumen')
     * @return string  Path file yang tersimpan di MinIO
     * @throws \InvalidArgumentException Jika format dokumen tidak didukung atau konten berbahaya.
     * @throws \RuntimeException Jika konfigurasi penyimpanan tidak lengkap atau penulisan gagal.
     */
    public function uploadBerkas($file, string $folder = 'dokumen'): string
    {
        $realPath = $file->getRealPath();
        if (!$realPath || !file_exists($realPath)) {
            throw new \InvalidArgumentException('Berkas tidak ditemukan.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($realPath);
        $ekstensi = $this->ekstensiDokumen((string) $mime, $realPath);

        if ($ekstensi === null) {
            throw new \InvalidArgumentException($this->pesanDokumenDitolak((string) $mime));
        }

        $content = file_get_contents($realPath);
        if ($this->containsPhpPayload($content)) {
            throw new \InvalidArgumentException('Berkas ditolak karena mengandung kode berbahaya.');
        }

        $path = trim($folder, '/') . '/' . Str::uuid() . '.' . $ekstensi;

        $this->tulis($path, $content, ['mimetype' => self::MIME_DARI_EKSTENSI[$ekstensi]]);

        return $path;
    }

    /**
     * MIME dokumen yang kami terima → ekstensi kunci berkas.
     *
     * "zip" di sini berarti kontainer OOXML yang belum dibedakan; nilai sebenarnya
     * ditentukan lewat isi arsip (lihat ekstensiDokumen()).
     */
    protected const MIME_DOKUMEN = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
    ];

    /** Ekstensi → ContentType yang ditulis ke object (agar browser memberi label benar). */
    protected const MIME_DARI_EKSTENSI = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'xls' => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'zip' => 'application/zip',
    ];

    /**
     * Tentukan ekstensi dokumen dari MIME dan, bila perlu, dari isi kontainer zip.
     *
     * @return string|null  null berarti format tidak didukung.
     */
    public function ekstensiDokumen(string $mime, ?string $realPath = null): ?string
    {
        $ekstensi = self::MIME_DOKUMEN[$mime] ?? null;

        if ($ekstensi === null) {
            return null;
        }

        if ($ekstensi === 'zip' && $realPath !== null) {
            $ekstensi = $this->ekstensiDariIsiZip($realPath) ?? 'zip';
        }

        return $ekstensi;
    }

    /**
     * Bedakan docx/xlsx/pptx dari zip biasa lewat nama bagian di dalam arsip OOXML.
     */
    protected function ekstensiDariIsiZip(string $realPath): ?string
    {
        $arsip = new \ZipArchive();

        if ($arsip->open($realPath) !== true) {
            return null;
        }

        $petunjuk = [
            'word/' => 'docx',
            'xl/' => 'xlsx',
            'ppt/' => 'pptx',
        ];

        $ditemukan = null;
        $batas = min((int) $arsip->numFiles, 400);

        for ($i = 0; $i < $batas; $i++) {
            $nama = (string) $arsip->getNameIndex($i);

            foreach ($petunjuk as $pola => $ekstensi) {
                if (str_starts_with($nama, $pola)) {
                    $ditemukan = $ekstensi;
                    break 2;
                }
            }
        }

        $arsip->close();

        return $ditemukan;
    }

    /**
     * Pesan penolakan dokumen dalam Bahasa Indonesia, menyebut format yang benar-benar
     * kami dukung supaya pengguna tidak menebak-nebak (RAR/PPT lama sengaja tidak didukung
     * karena libmagic tidak dapat membedakannya secara andal).
     */
    public function pesanDokumenDitolak(string $mime): string
    {
        $rendah = strtolower(trim($mime));

        if (str_contains($rendah, 'rar')) {
            return 'Format RAR tidak didukung. Kemas ulang berkas menjadi ZIP, atau unggah PDF/DOC/DOCX/XLS/XLSX/PPTX.';
        }

        if (in_array($rendah, ['application/vnd.ms-powerpoint', 'application/powerpoint', 'application/x-msdownload'], true)) {
            return 'Format PowerPoint lama (.ppt) tidak dapat dikenali dengan andal. Simpan sebagai .pptx lalu unggah kembali.';
        }

        return 'Format dokumen tidak didukung. Yang diperbolehkan: PDF, DOC, DOCX, XLS, XLSX, PPTX, dan ZIP.';
    }

    /**
     * Ekstensi hasil pencocokan konten untuk berkas yang akan diunggah, huruf kapital.
     *
     * Dipakai komponen yang menyimpan kolom ekstensi_berkas agar nilai di DB selalu sama
     * dengan ekstensi kunci object di bucket (bukan ekstensi dari nama file klien).
     */
    public function ekstensiDariFile($file): string
    {
        $realPath = method_exists($file, 'getRealPath') ? $file->getRealPath() : null;

        if (!$realPath || !file_exists($realPath)) {
            return 'FILE';
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($realPath);
        $dokumen = $this->ekstensiDokumen($mime, $realPath);

        if ($dokumen !== null) {
            return strtoupper($dokumen);
        }

        $gambar = array_flip([
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ])[$mime] ?? null;

        return strtoupper($gambar ?? ($this->getEkstensi($file) ?: 'FILE'));
    }

    /**
     * Periksa apakah konten berkas mengandung tag pembuka PHP (indikator polyglot shell/backdoor).
     *
     * Sengaja hanya memindai tag PHP yang praktis tidak mungkin muncul acak pada data biner sah,
     * bukan nama fungsi (eval/system/exec) atau pola `<% %>`. Pola short-echo `<?=` (3 byte) juga
     * dibuang karena terlalu pendek: pada JPEG/PNG ber-entropi tinggi urutan byte `3C 3F 3D` dapat
     * muncul secara kebetulan sehingga foto normal ikut tertolak (false positive). Tag `<?php` dan
     * `__halt_compiler` tetap diblokir. Objek disimpan private di MinIO dengan nama UUID dan hanya
     * diakses lewat signed URL, sehingga tidak pernah dieksekusi sebagai PHP — pola yang lolos
     * bukan risiko eksekusi.
     */
    protected function containsPhpPayload(string $content): bool
    {
        $polaTagPhp = [
            '/<\?php/i',
            '/__halt_compiler\s*\(/i',
        ];

        foreach ($polaTagPhp as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hapus file dari MinIO berdasarkan path.
     * Tidak error jika file tidak ditemukan.
     *
     * @param  string|null  $path
     * @return bool
     */
    public function hapusFile(?string $path): bool
    {
        if (empty($path)) {
            return false;
        }

        // Jangan hapus jika path adalah URL eksternal (http/https)
        if (Str::startsWith($path, ['http://', 'https://'])) {
            return false;
        }

        try {
            return Storage::disk($this->disk())->delete($path);
        } catch (\Throwable $e) {
            // Abaikan error penghapusan
            return false;
        }
    }

    /**
     * Generate temporary signed URL untuk mengakses file private di MinIO.
     *
     * Default 12 jam (720 menit): halaman daftar/admin yang terbuka lama tidak boleh
     * kehilangan gambar di tengah sesi — sebelumnya 60 menit dan lightbox menyimpan URL
     * yang lalu kedaluwarsa. Pemanggil yang butuh umur pendek dapat memberi nilai sendiri.
     *
     * @param  string|null  $path
     * @param  int  $menitExpiry  Durasi signed URL dalam menit
     * @param  array  $opsiGet  Opsi GetObject AWS, mis. ['ResponseContentDisposition' => ...]
     * @return string|null  Signed URL atau null jika path kosong / pencetakan gagal
     */
    public function getTemporaryUrl(?string $path, int $menitExpiry = 720, array $opsiGet = []): ?string
    {
        if (empty($path)) {
            return null;
        }

        // Path berupa URL eksternal — kembalikan langsung
        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        try {
            return Storage::disk($this->disk())->temporaryUrl(
                $path,
                now()->addMinutes($menitExpiry),
                $opsiGet
            );
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Cek apakah path adalah URL eksternal (bukan path MinIO).
     */
    public function isUrlEksternal(?string $path): bool
    {
        if (empty($path)) {
            return false;
        }
        return Str::startsWith($path, ['http://', 'https://']);
    }

    /**
     * Ambil isi mentah berkas dari MinIO (atau URL eksternal).
     */
    public function getIsiFile(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        try {
            return $this->isUrlEksternal($path)
                ? @file_get_contents($path)
                : Storage::disk($this->disk())->get($path);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Ambil ukuran file yang diupload dalam format human-readable.
     */
    public function getUkuranBerkas($file): string
    {
        $bytes = $file->getSize();

        if ($bytes < 1024) {
            return $bytes . ' B';
        } elseif ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        } else {
            return round($bytes / (1024 * 1024), 1) . ' MB';
        }
    }

    /**
     * Ambil ekstensi file dalam huruf kapital.
     */
    public function getEkstensi($file): string
    {
        return strtoupper($file->getClientOriginalExtension() ?: 'FILE');
    }
}
