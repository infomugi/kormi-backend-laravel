<?php

namespace App\Models\Kormi;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends ModelDasar
{
    protected $table = 'event_kegiatan';

    protected $casts = [
        'tanggal_mulai' => 'date',
        'tanggal_selesai' => 'date',
        'status_publikasi' => 'boolean',
        'tahun_edisi' => 'integer',
    ];

    public function kategoriEvent(): BelongsTo
    {
        return $this->belongsTo(KategoriEvent::class, 'kategori_event_id');
    }

    public function cabang(): HasMany
    {
        return $this->hasMany(EventCabang::class, 'event_id');
    }

    public function klasemen(): HasMany
    {
        return $this->hasMany(EventKlasemenMedali::class, 'event_id');
    }

    public function jadwal(): HasMany
    {
        return $this->hasMany(EventJadwal::class, 'event_id');
    }

    /**
     * Kolom banner_url & logo_event_url hanya menyimpan PATH object di bucket (private),
     * bukan URL. Mencetaknya langsung ke <img src> selalu berujung 404, jadi kedua accessor
     * ini menandatangani URL saat halaman dirender. Nama accessor sengaja tidak sama dengan
     * nama kolom: accessor yang menimpa kolom akan ikut terisi ke form edit dan tersimpan
     * kembali sebagai URL bertanda tangan (data korup).
     */
    public function getBannerGambarUrlAttribute(): ?string
    {
        return $this->signGambar($this->banner_url ?? null);
    }

    public function getLogoEventGambarUrlAttribute(): ?string
    {
        return $this->signGambar($this->logo_event_url ?? null);
    }

    private function signGambar(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($path);
    }
}
