<?php

namespace App\Models\Kormi;

use App\Models\Master\Kecamatan;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sapras extends ModelDasar
{
    protected $table = 'sarpras_fasilitas';

    public function kecamatan(): BelongsTo
    {
        return $this->belongsTo(Kecamatan::class, 'kecamatan_id');
    }

    /**
     * URL foto yang bisa langsung dimuat (path bucket ditandatangani, URL eksternal
     * diteruskan, kosong memakai foto cadangan).
     *
     * B-3 (Ronde 6): accessor ini dulu memakai nama kolomnya sendiri (getFotoUrlAttribute),
     * sehingga $sapras->foto_url menghasilkan URL ~412 karakter. Nilai itu dibaca komponen
     * admin ke properti form lalu ditulis balik ke varchar(255) -> SQLSTATE[22001] 1406 =
     * HTTP 500, dan hapusFile() menolak bekerja karena yang diterima URL http(s) sehingga
     * objek bucket yatim. Nama accessor sekarang foto_full_url seperti pola model lain;
     * foto_url kembali berarti isi kolom apa adanya.
     */
    public function getFotoFullUrlAttribute(): string
    {
        $val = $this->attributes['foto_url'] ?? null;

        if (empty($val)) {
            return 'https://images.unsplash.com/photo-1459865264687-595d652de67e?q=80&w=800';
        }

        if (str_starts_with($val, 'http://') || str_starts_with($val, 'https://')) {
            return $val;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($val) 
            ?? 'https://images.unsplash.com/photo-1459865264687-595d652de67e?q=80&w=800';
    }
}

