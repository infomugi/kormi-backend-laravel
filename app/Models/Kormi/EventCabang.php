<?php

namespace App\Models\Kormi;

use App\Models\Kormi\Inorga;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventCabang extends ModelDasar
{
    protected $table = 'event_cabang';

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function inorga(): BelongsTo
    {
        return $this->belongsTo(Inorga::class, 'inorga_id');
    }

    /**
     * aturan_juknis_url berisi path berkas (mis. "event/juknis/uuid.pdf") di disk upload,
     * sehingga link unduhan/preview harus ditandatangani setiap kali halaman dirender.
     * Nama accessor != nama kolom supaya form edit tetap membaca path mentah.
     */
    public function getAturanJuknisTautanUrlAttribute(): ?string
    {
        $path = $this->aturan_juknis_url;

        if (empty($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($path);
    }
}
