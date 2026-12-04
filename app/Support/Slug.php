<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pembantu penulisan kolom `slug` yang berindex UNIQUE.
 *
 * Panel admin menurunkan slug otomatis dari nama (inorga, album galeri, kategori berita).
 * Bila nilainya sama dengan slug yang sudah dipakai baris lain, MySQL menolak dengan
 * SQLSTATE[23000] 1062 dan layar balas HTTP 500 tanpa pesan. Kelas ini menambahkan
 * sufiks -2, -3, ... sampai slug belum dipakai, meniru Berita::slugUnik() untuk permukaan
 * lain tanpa mengubah model.
 *
 * Pemeriksaan memakai query tabel langsung (bukan Eloquent) supaya baris yang masih ada di
 * tempat sampah ikut terlihat — index UNIQUE tidak peduli apakah barisnya sudah di-soft-delete.
 */
final class Slug
{
    /**
     * @param  string       $table         nama tabel tujuan (mis. kormi_inorga)
     * @param  string       $dasar         teks yang akan dislug
     * @param  string|null  $kecualikanId  id baris yang sedang disimpan (agar tidak menamai dirinya sendiri)
     * @param  int          $maksPanjang   panjang kolom slug, dipakai untuk menyisakan ruang sufiks
     */
    public static function unik(
        string $table,
        string $dasar,
        ?string $kecualikanId = null,
        string $kolom = 'slug',
        int $maksPanjang = 150,
    ): string {
        $slug = Str::slug($dasar);

        if ($slug === '') {
            $slug = 'item';
        }

        // Ruang untuk sufiks terpanjang yang mungkin dipakai (-99 = 3 karakter).
        $potong = max(1, $maksPanjang - 3);
        $dasarSlug = Str::limit($slug, $potong, '');

        $slug = $dasarSlug;
        $nomor = 1;
        while (static::terpakai($table, $kolom, $slug, $kecualikanId)) {
            $nomor++;
            $slug = $dasarSlug . '-' . $nomor;
        }

        return $slug;
    }

    /** Apakah nilai slug sudah dipakai baris lain di tabel ini? */
    public static function terpakai(
        string $table,
        string $kolom,
        string $slug,
        ?string $kecualikanId = null,
    ): bool {
        return DB::table($table)
            ->where($kolom, $slug)
            ->when($kecualikanId, fn($q) => $q->where('id', '!=', $kecualikanId))
            ->exists();
    }
}
