<?php

namespace App\Models\Content;

use App\Models\Core\Pengguna;

use App\Models\Core\ModelDasar;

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

    public function getEstimasiMenitBacaAttribute(): int
    {
        $jumlahKata = str_word_count(strip_tags($this->isi_konten ?? ''));
        return max(1, (int) ceil($jumlahKata / 200));
    }
}

