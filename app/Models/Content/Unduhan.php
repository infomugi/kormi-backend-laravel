<?php

namespace App\Models\Content;

use App\Models\Core\Pengguna;

use App\Models\Core\ModelDasar;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Unduhan extends ModelDasar
{
    use SoftDeletes;

    const DELETED_AT = 'dihapus_pada';

    protected $table = 'media_unduhan';

    protected $casts = [
        'status_publik' => 'boolean',
        'jumlah_unduhan' => 'integer',
    ];

    public function kategori(): BelongsTo
    {
        return $this->belongsTo(KategoriUnduhan::class, 'kategori_id');
    }

    public function pengunggah(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'pengunggah_id');
    }

    /**
     * Nama berkas saat diunduh: judul yang sudah dibersihkan + ekstensi ASLI berkas
     * (kolom ekstensi_berkas, bukan ekstensi kunci object), contoh: "jadwal-kormi-2026.docx".
     */
    public function getNamaBerkasAttribute(): string
    {
        $dasar = \Illuminate\Support\Str::slug($this->judul_dokumen ?: 'dokumen');
        $ekstensi = strtolower(trim((string) ($this->ekstensi_berkas ?: 'pdf')));

        return $dasar !== '' ? $dasar . '.' . $ekstensi : 'dokumen.' . $ekstensi;
    }

    /** URL berkas (untuk pratinjau); null bila belum ada berkasnya. */
    public function getBerkasUrlAttribute(): ?string
    {
        if (empty($this->berkas_path)) {
            return null;
        }

        if (str_starts_with($this->berkas_path, 'http://') || str_starts_with($this->berkas_path, 'https://')) {
            return $this->berkas_path;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl($this->berkas_path);
    }

    /**
     * URL unduh dengan Content-Disposition "attachment" memakai nama berkas asli,
     * supaya browser menyimpan "jadwal.docx" dan bukan UUID di dalam bucket.
     */
    public function getTautanUnduhanAttribute(): ?string
    {
        if (empty($this->berkas_path)) {
            return null;
        }

        if (str_starts_with($this->berkas_path, 'http://') || str_starts_with($this->berkas_path, 'https://')) {
            return $this->berkas_path;
        }

        return app(\App\Services\StorageService::class)->getTemporaryUrl(
            $this->berkas_path,
            720,
            ['ResponseContentDisposition' => 'attachment; filename="' . $this->nama_berkas . '"']
        );
    }
}
