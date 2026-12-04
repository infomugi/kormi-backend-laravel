<?php

namespace App\Models\Kormi;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApmoPenerima extends ModelDasar
{
    protected $table = 'kormi_apmo_penerima';

    public function tahun(): BelongsTo
    {
        return $this->belongsTo(ApmoTahun::class, 'apmo_tahun_id');
    }

    /**
     * URL foto yang bisa langsung dimuat.
     *
     * B-3 (Ronde 6): accessor ini dulu bernama getFotoUrlAttribute, jadi $model->foto_url
     * mengembalikan URL bertanda tangan (~412 karakter), bukan isi kolom. Komponen admin
     * memakai nilai itu untuk mengisi properti form lalu menyimpannya kembali ke kolom
     * varchar(255) -> SQLSTATE[22001] 1406 = HTTP 500, dan hapusFile() menolak menghapus
     * objek karena yang diterima URL http(s). Sekarang nama accessor foto_full_url, sama
     * seperti PengurusModel/KordikPengurus/LinimasaSejarah, sehingga foto_url selalu berisi
     * path mentah dan foto_full_url versi termuatnya.
     */
    public function getFotoFullUrlAttribute(): ?string
    {
        $val = $this->attributes['foto_url'] ?? null;

        if (empty($val)) {
            return null;
        }

        if (str_starts_with($val, 'http://') || str_starts_with($val, 'https://')) {
            return $val;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($val);
    }
}

