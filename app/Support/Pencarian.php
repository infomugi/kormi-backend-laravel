<?php

namespace App\Support;

/**
 * Pembantu pencarian teks untuk query LIKE di panel admin.
 *
 * Dipakai oleh komponen yang kolom pencariannya ditulis manual (galeri, unduhan, menu):
 *  - `%` dan `_` pada ketikan pengguna adalah wildcard SQL, bukan bagian dari kata yang
 *    dicari, jadi keduanya di-escape supaya "100%" tidak mencocokkan semua baris;
 *  - term yang sudah di-trim dan terlalu panjang (kemungkinan tempelan paste) tidak
 *    dijadikan filter sama sekali, bukan memunculkan hasil acak.
 *
 * Nilai kembali null berarti "tidak ada filter", sehingga aman dipakai sebagai kondisi
 * pertama `when()`:
 *
 *   $pola = Pencarian::polaLike($this->cari);
 *   $query->when($pola, fn ($q, $p) => $q->where(fn ($s) => $s->where('judul', 'like', $p)));
 */
final class Pencarian
{
    /** Panjang term maksimal yang masih dipakai sebagai filter. */
    private const MAKS_PANJANG = 100;

    /**
     * Pola `%…%` yang sudah di-escape, atau null bila term kosong / terlalu panjang.
     */
    public static function polaLike(?string $term): ?string
    {
        $term = trim(preg_replace('/\s+/u', ' ', (string) $term));

        if ($term === '' || mb_strlen($term) > self::MAKS_PANJANG) {
            return null;
        }

        return '%' . addcslashes($term, '\\%_') . '%';
    }

    /**
     * Term yang sudah dinormalkan (trim + lower) untuk query `LOWER(kolom) LIKE ?`.
     * Escape wildcard tetap dipakai agar pola yang dikirim ke `whereRaw` aman.
     */
    public static function polaLower(?string $term): ?string
    {
        $pola = self::polaLike($term);

        return $pola === null ? null : mb_strtolower($pola);
    }
}
