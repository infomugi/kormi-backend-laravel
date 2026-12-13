<?php

namespace App\Http\Controllers;

use App\Models\Content\Berita;
use App\Services\StorageService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menyajikan gambar sampul berita lewat URL publik yang stabil.
 *
 * og:image harus bisa diambil crawler kapan saja. Kolom media_berita.gambar_utama
 * hanya menyimpan path object di disk upload privat, dan accessor lama
 * (gambar_url) menghasilkan pre-signed URL 12 jam yang berubah tiap render serta
 * 403 setelah kedaluwarsa di cache Facebook/WhatsApp. Rute ini membaca bytes
 * langsung dari disk upload sehingga URL-nya tetap sama dan tidak pernah
 * mengandung X-Amz-*.
 *
 * Hanya artikel published (dan tidak terhapus) yang boleh diakses; draft,
 * arsip, atau slug yang tidak ada menghasilkan 404. Rute ini tidak menaikkan
 * jumlah_dilihat dan tidak membutuhkan sesi/CSRF.
 *
 * Artikel published yang sampulnya kosong / objeknya hilang / stream-nya gagal
 * membaca menghasilkan 302 ke gambar brand config('seo.default_image') dengan
 * Cache-Control pendek, bukan 404, supaya share preview tetap punya gambar.
 */
class BeritaGambarController extends Controller
{
    /** Ekstensi gambar yang boleh disajikan → MIME. Selain ini dianggap 404. */
    private const TIPE_MIME = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    public function __invoke(string $slug): Response
    {
        $berita = Berita::query()
            ->where('slug', $slug)
            ->where('status_publikasi', 'published')
            ->firstOrFail();

        $path = trim((string) $berita->gambar_utama);

        // Artikel published tanpa sampul: jangan 404 ke crawler, sajikan
        // gambar brand bawaan supaya share preview tetap punya gambar.
        if ($path === '') {
            return $this->gambarBawaan();
        }

        // URL eksternal: teruskan tanpa mengunduh ulang.
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return redirect()->away($path);
        }

        $ekstensi = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = self::TIPE_MIME[$ekstensi] ?? null;

        // Hanya gambar raster yang dikenal; mencegah rute ini menjadi proxy
        // berkas bucket lain (PDF, dokumen) bila kolom berisi path aneh.
        if ($mime === null || str_contains($path, '..') || str_contains($path, "\0")) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $disk = app(StorageService::class)->disk();
        $penyimpanan = Storage::disk($disk);

        // Objek hilang/tak terbaca pada artikel published jatuh ke gambar brand.
        // Redirect 302 tidak di-cache permanen; crawler akan mengambil ulang
        // dan membaca og:image brand yang juga dipakai halaman detail.
        if (! $penyimpanan->exists($path)) {
            return $this->gambarBawaan();
        }

        $stream = $penyimpanan->readStream($path);

        if (! is_resource($stream)) {
            return $this->gambarBawaan();
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, Response::HTTP_OK, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Fallback gambar brand untuk artikel published yang sampulnya kosong,
     * hilang di bucket, atau tidak terbaca.
     *
     * Kenapa redirect (bukan stream bytes): berkas og-default.jpg ada di folder
     * public dan sudah disajikan web server/CDN sebagai berkas statis, jadi
     * lebih murah daripada dibaca ulang lewat PHP setiap kali crawler mampir.
     *
     * Kenapa 302 dengan Cache-Control pendek (bukan 301/max-age=86400):
     * URL /berita/{slug}/gambar harus tetap stabil, TAPI isinya boleh berubah
     * menjadi sampul asli begitu admin mengunggah gambar. Redirect permanen atau
     * cache 24 jam akan "mengunci" gambar brand di cache Facebook/WhatsApp
     * sehingga preview artikel tetap salah sampai entri cache-nya kedaluwarsa.
     * 302 + max-age=300 membuat fallback cepat diperbaiki tanpa 500/404.
     */
    private function gambarBawaan(): Response
    {
        $gambarBrand = (string) config('seo.default_image');

        // Berkas brand tidak ada di disk publik: lebih baik 404 jujur daripada
        // redirect ke URL yang juga 404 (crawler menyimpan entri kosong).
        if ($gambarBrand === '' || ! is_readable(public_path($gambarBrand))) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return redirect()->away(asset($gambarBrand))
            ->withHeaders([
                'Cache-Control' => 'public, max-age=300',
                'X-Content-Type-Options' => 'nosniff',
            ]);
    }
}
