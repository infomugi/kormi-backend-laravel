<?php

namespace App\Models\Kormi;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\HasMany;

class SdiProgram extends ModelDasar
{
    protected $table = 'kormi_sdi_program';

    public function jadwal(): HasMany
    {
        return $this->hasMany(SdiJadwal::class, 'program_id');
    }

    /**
     * Kolom banner_url menyimpan path object private di bucket; accessor ini menghasilkan
     * URL bertanda tangan segar saat dirender. Nama sengaja dibedakan dari kolom agar nilai
     * yang dibaca form edit tetap path, bukan URL bertanda tangan.
     */
    public function getBannerGambarUrlAttribute(): ?string
    {
        $path = $this->attributes['banner_url'] ?? null;

        if (empty($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($path);
    }
}
