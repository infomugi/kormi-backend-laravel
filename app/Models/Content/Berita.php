<?php

namespace App\Models\Content;

use App\Models\Core\Pengguna;

use App\Models\Core\ModelDasar;
use App\Support\KontenBerita;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Berita extends ModelDasar
{
    use SoftDeletes;

    const DELETED_AT = 'dihapus_pada';

    protected $table = 'media_berita';

    protected $casts = [
        'status_unggulan' => 'boolean',
        'tanggal_publikasi' => 'datetime',
        'jumlah_dilihat' => 'integer',
    ];

    public function kategori(): BelongsTo
    {
        return $this->belongsTo(KategoriBerita::class, 'kategori_id');
    }

    public function penulis(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'penulis_id');
    }

    /**
     * Slug yang dijamin belum dipakai baris lain, TERMASUK baris yang masih ada di tempat
     * sampah (media_berita.slug berindex UNIQUE dan SoftDeletes tidak menghapus nilainya).
     * Akhiran -2, -3, ... dipakai berurutan supaya hasilnya dapat ditebak dan tidak pernah
     * gagal karena kebetulan (pengganti rand() yang lama).
     */
    public static function slugUnik(string $dasar, ?string $kecualikanId = null): string
    {
        $slug = Str::slug($dasar) ?: 'berita';
        $slug = (string) Str::limit($slug, 190, '');
        $final = $slug;
        $nomor = 2;

        while (static::withTrashed()
            ->where('slug', $final)
            ->when($kecualikanId, fn ($q) => $q->where('id', '!=', $kecualikanId))
            ->exists()) {
            $final = $slug . '-' . $nomor++;
        }

        return $final;
    }

    public function getGambarUrlAttribute(): string
    {
        if (empty($this->gambar_utama)) {
            return 'https://images.unsplash.com/photo-1517649763962-0c623066013b?q=80&w=800';
        }

        if (str_starts_with($this->gambar_utama, 'http://') || str_starts_with($this->gambar_utama, 'https://')) {
            return $this->gambar_utama;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($this->gambar_utama) 
            ?? 'https://images.unsplash.com/photo-1517649763962-0c623066013b?q=80&w=800';
    }

    /**
     * URL gambar yang stabil untuk og:image / twitter:image.
     *
     * Berbeda dari getGambarUrlAttribute() yang memakai pre-signed URL berumur
     * 12 jam (berubah setiap render, 403 setelah kedaluwarsa di cache sharer),
     * accessor ini mengarah ke rute publik /berita/{slug}/gambar yang menyajikan
     * bytes langsung dari disk upload. URL eksternal diteruskan apa adanya.
     *
     * Mengembalikan null bila kolom kosong supaya pemanggil bisa memakai gambar
     * brand statis — bukan URL Unsplash generik — sebagai og:image cadangan.
     */
    public function getGambarSeoUrlAttribute(): ?string
    {
        $path = trim((string) $this->gambar_utama);

        if ($path === '') {
            return null;
        }

        // URL absolut (http/https) dipakai apa adanya: ia diambil langsung dari
        // CDN oleh crawler, bukan lewat rute /berita/{slug}/gambar, sehingga
        // daftar ekstensi raster tidak berlaku. URL stok seperti
        // https://images.unsplash.com/photo-…?ixlib=… tidak punya ekstensi sama
        // sekali di path-nya padahal merespons image/jpeg — menyaringnya di sini
        // justru membuat artikel kehilangan sampul aslinya.
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        // Yang disaring hanyalah path disk privat: rute /berita/{slug}/gambar
        // hanya mau menyajikan jpg/jpeg/png/webp/gif. Sampul svg/ico/PDF akan
        // 404 di rute itu, jadi jatuh ke gambar brand bawaan sejak di meta.
        $jalur = (string) parse_url($path, PHP_URL_PATH);
        $ekstensi = strtolower(pathinfo($jalur, PATHINFO_EXTENSION));

        if (! in_array($ekstensi, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return null;
        }

        return route('berita.gambar', ['slug' => $this->slug]);
    }

    public function getIsiKontenHtmlAttribute(): string
    {
        return KontenBerita::keHtml($this->isi_konten);
    }

    /**
     * Ringkasan layak tampil sebagai pull-quote.
     *
     * Data produksi memuat ringkasan pendek seperti "FORMASPROV JABAR" yang
     * bukan kalimat pembuka; ambangnya disamakan dengan deskripsiSeo().
     */
    public function ringkasanLayak(int $minimal = 50): bool
    {
        return mb_strlen($this->ringkasanBersih()) >= $minimal;
    }

    private function ringkasanBersih(): string
    {
        $teks = html_entity_decode(strip_tags((string) $this->ringkasan), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $teks));
    }

    /**
     * Deskripsi ringkas untuk meta description / og:description.
     *
     * Kolom ringkasan di produksi bisa saja berisi label pendek seperti
     * "FORMASPROV JABAR" (14 karakter) yang tidak berguna sebagai deskripsi;
     * karenanya ringkasan hanya dipakai bila cukup panjang, selain itu diambil
     * dari isi artikel. Selalu satu baris, tanpa tag HTML, maksimal 160 karakter.
     * Selalu membaca `isi_konten` RAW (bukan HTML hasil format tampilan) agar
     * meta description tidak pernah berisi markup.
     */
    public function deskripsiSeo(int $maks = 160): string
    {
        $rapikan = static function (?string $html): string {
            $teks = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return trim((string) preg_replace('/\s+/u', ' ', $teks));
        };

        $ringkasan = $this->ringkasanBersih();
        $sumber = mb_strlen($ringkasan) >= 50 ? $ringkasan : $rapikan($this->isi_konten);

        if (mb_strlen($sumber) <= $maks) {
            return $sumber;
        }

        // Str::limit menambahkan "..." di luar batas; sisakan 3 karakter agar
        // total tetap <= $maks.
        return rtrim((string) Str::limit($sumber, max(1, $maks - 3), '...'));
    }

    public function getEstimasiMenitBacaAttribute(): int
    {
        $jumlahKata = str_word_count(strip_tags($this->isi_konten ?? ''));
        return max(1, (int) ceil($jumlahKata / 200));
    }
}

