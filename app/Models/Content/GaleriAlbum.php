<?php

namespace App\Models\Content;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\HasMany;

class GaleriAlbum extends ModelDasar
{
    protected $table = 'media_galeri_album';

    protected $casts = [
        'tanggal_kegiatan' => 'date',
        'status_tampil' => 'boolean',
    ];

    public function foto(): HasMany
    {
        return $this->hasMany(GaleriFoto::class, 'album_id')->orderBy('urutan', 'asc');
    }

    /**
     * Blade sudah memanggil $album->gambar_sampul_url, accessor-nya belum ada sehingga
     * sampul album selalu jatuh ke placeholder. Kolomnya (gambar_sampul) hanya menyimpan path
     * object private, jadi URL-nya ditandatangani saat dirender.
     */
    public function getGambarSampulUrlAttribute(): ?string
    {
        $path = $this->attributes['gambar_sampul'] ?? null;

        if (empty($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($path);
    }
}
