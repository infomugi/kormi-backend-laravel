<?php

namespace App\Support;

/**
 * Referensi berkas (foto) yang disematkan di dalam naskah artikel (isi_konten).
 *
 * Nilai yang disimpan ke database adalah PATH object storage saja, contoh
 * "berita/konten/<uuid>.jpg", BUKAN signed URL. Tanda tangan URL dicetak ulang
 * setiap halaman dibuka lewat rute publik /berkas/{key} yang menjawab 302 ke
 * temporaryUrl berumur pendek. Dengan begitu naskah artikel tetap bersih,
 * portable antar environment, dan tidak mengikat domain atau expire di tengah jalan.
 */
class BerkasKonten
{
    /**
     * Prefix object storage yang boleh dibaca publik lewat /berkas.
     *
     * Hanya prefix yang benar-benar ditulis aplikasi untuk gambar di dalam body
     * artikel. Foto lain (galeri, angket, absensi, dokumen unduhan) punya kolom
     * sendiri dan di-sign lewat accessor model, jadi tidak perlu — dan tidak boleh
     * — dibuka lewat rute ini supaya aplikasi tidak menjadi proxy objek bucket
     * secara umum.
     *
     * @var list<string>
     */
    public const PREFIX_DIIZINKAN = [
        'berita/konten',
    ];

    /** Ekstensi gambar yang dapat dihasilkan StorageService::uploadGambar(). */
    public const EKSTENSI_DIIZINKAN = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Umur signed URL yang dicetak saat halaman dibuka, dalam menit. */
    public const UMUR_TANDA_TANGAN_MENIT = 15;

    /**
     * Umur cache redirect di browser/CDN dalam detik.
     * HARUS lebih kecil dari UMUR_TANDA_TANGAN_MENIT * 60 supaya Location yang
     * tersimpan di cache tidak pernah kedaluwarsa sebelum dipakai.
     */
    public const UMUR_CACHE_DETIK = 600;

    /**
     * Reference path yang ditanam ke dalam HTML/Markdown naskah artikel.
     *
     * Root-relative (bukan absolut) agar tidak mengikat APP_URL environment mana pun.
     */
    public static function pathEmbed(string $kunci): string
    {
        return '/berkas/' . implode('/', array_map(
            static fn (string $bagian): string => rawurlencode($bagian),
            explode('/', trim($kunci, '/'))
        ));
    }

    /**
     * Validasi & normalisasi kunci yang diminta lewat /berkas.
     *
     * Mengembalikan path object yang aman, atau null bila permintaan di luar
     * allowlist (termasuk path traversal, URL absolut, karakter kontrol, atau
     * key dengan subfolder/ekstensi lain).
     */
    public static function kunciAman(mixed $mentah): ?string
    {
        if (!is_string($mentah) || $mentah === '' || strlen($mentah) > 300) {
            return null;
        }

        // Karakter kontrol, backslash, query dan fragment tidak pernah jadi bagian key.
        if (preg_match('/[\x00-\x1F\x7F\\\\?#]/', $mentah)) {
            return null;
        }

        // URL absolut (http://, https://, s3://, dst.) ditolak: rute ini hanya menerima key.
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $mentah)) {
            return null;
        }

        $kunci = trim($mentah, '/');

        foreach (self::PREFIX_DIIZINKAN as $prefix) {
            if (!str_starts_with($kunci, $prefix . '/')) {
                continue;
            }

            $nama = substr($kunci, strlen($prefix) + 1);

            // Satu level file saja di dalam prefix: tidak ada '/' lagi (menggugurkan '../').
            if ($nama === '' || str_contains($nama, '/')) {
                return null;
            }

            // Harus dimulai alfanumerik (menolak '..' dan '.env'), satu titik untuk ekstensi
            // saja (menolak shell.php.jpg / aa.jpg.jpg), tanpa karakter lain.
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}\.[A-Za-z0-9]{2,5}$/', $nama)) {
                return null;
            }

            $ekstensi = strtolower(pathinfo($nama, PATHINFO_EXTENSION));

            return in_array($ekstensi, self::EKSTENSI_DIIZINKAN, true) ? $prefix . '/' . $nama : null;
        }

        return null;
    }

    /**
     * Buat referensi /berkas menjadi absolut untuk konsumen di luar situs
     * (mis. jawaban API / berita mobile app yang tidak punya basis URL sendiri).
     *
     * URL eksternal yang sudah disematkan penulis sengaja tidak disentuh.
     */
    public static function keAbsolute(?string $isi): string
    {
        if ($isi === null || $isi === '' || !str_contains($isi, '/berkas/')) {
            return (string) $isi;
        }

        $basis = rtrim((string) config('app.url', ''), '/');

        return str_replace(
            ['src="/berkas/', 'src=\'/berkas/', '](/berkas/'],
            ['src="' . $basis . '/berkas/', 'src=\'' . $basis . '/berkas/', '](' . $basis . '/berkas/'],
            $isi
        );
    }
}
