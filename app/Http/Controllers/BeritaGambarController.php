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

        if ($path === '') {
            abort(Response::HTTP_NOT_FOUND);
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

        if (! $penyimpanan->exists($path)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $stream = $penyimpanan->readStream($path);

        if (! is_resource($stream)) {
            abort(Response::HTTP_NOT_FOUND);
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
}
