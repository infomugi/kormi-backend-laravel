<?php

namespace App\Http\Controllers;

use App\Services\StorageService;
use App\Support\BerkasKonten;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membuka berkas yang path-nya tersimpan di dalam naskah artikel (isi_konten).
 *
 * Naskah hanya menyimpan "/berkas/<key>". Rute ini mencetak signed URL baru
 * setiap permintaan, lalu me-redirect (302) ke object storage. Jadi tidak ada
 * URL bertanda tangan berumur satu tahun yang tertanam permanen di database,
 * dan gambar tetap tampil di halaman admin, frontend, mobile, API, email,
 * maupun ekspor PDF.
 */
class BerkasController extends Controller
{
    /**
     * GET /berkas/{key}
     */
    public function tampilkan(string $key): Response
    {
        $kunci = BerkasKonten::kunciAman($key);

        if ($kunci === null) {
            // Bukan key upload artikel (traversal, URL absolut, prefix lain): perlakukan
            // sebagai tidak ditemukan agar rute ini tidak menjadi proxy bucket umum.
            abort(404);
        }

        /** @var StorageService $storage */
        $storage = app(StorageService::class);

        // Pastikan object ada sebelum me-redirect, supaya pengguna tidak masuk ke
        // error bucket (AccessDenied / NoSuchKey) yang membingungkan. Resolusi disk
        // diambil dari StorageService supaya tidak ada dua salinan aturan konfigurasi.
        if (!$storage->exists($kunci)) {
            abort(404);
        }

        $url = $storage->getTemporaryUrl($kunci, BerkasKonten::UMUR_TANDA_TANGAN_MENIT);

        if (empty($url)) {
            report(new \RuntimeException('Signed URL berkas konten gagal dicetak (disk ' . $storage->disk() . ').'));

            abort(Response::HTTP_SERVICE_UNAVAILABLE, 'Berkas sementara tidak dapat ditampilkan. Silakan muat ulang halaman.');
        }

        // Cache redirect-nya (bukan isinya) lebih pendek dari umur signed URL, sehingga
        // penandatanganan tidak terjadi pada setiap permintaan gambar.
        // "private", bukan "public": Location berisi X-Amz-Credential + X-Amz-Signature,
        // jadi respons 302 ini adalah materi kredensial sementara yang tidak boleh
        // disimpan proxy/shared cache meskipun umur entri (600 d) lebih pendek dari TTL (900 d).
        $respons = redirect()->away($url);
        $respons->headers->set('Cache-Control', 'private, max-age=' . BerkasKonten::UMUR_CACHE_DETIK);
        $respons->headers->set('X-Content-Type-Options', 'nosniff');
        $respons->headers->set('Referrer-Policy', 'no-referrer');

        return $respons;
    }
}
