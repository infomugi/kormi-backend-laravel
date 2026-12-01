<?php

namespace App\Models\Core;

class PengaturanSitus extends ModelDasar
{
    protected $table = 'sys_pengaturan_situs';

    protected $guarded = ['id'];

    /**
     * Ambil nilai pengaturan berdasarkan kunci.
     */
    public static function ambil(string $kunci, $default = null): ?string
    {
        $pengaturan = static::where('kunci_pengaturan', $kunci)->first();
        return $pengaturan?->nilai_pengaturan ?? $default;
    }

    /**
     * Simpan atau perbarui nilai pengaturan.
     */
    public static function simpan(string $kunci, ?string $nilai, string $kelompok = 'umum'): static
    {
        return static::updateOrCreate(
            ['kunci_pengaturan' => $kunci],
            ['nilai_pengaturan' => $nilai, 'kelompok' => $kelompok]
        );
    }

    /**
     * Ambil semua pengaturan dalam satu kelompok.
     */
    public static function kelompok(string $kelompok): \Illuminate\Database\Eloquent\Collection
    {
        return static::where('kelompok', $kelompok)->get();
    }

    /**
     * URL logo situs untuk dipakai di <img>. Nilai di DB hanya menyimpan path object
     * (bucket-nya private), jadi path ditandatangani dulu; URL eksternal diteruskan apa adanya.
     */
    public static function tautanLogo(): ?string
    {
        return static::tautanBerkas('logo_path');
    }

    /**
     * URL favicon untuk <link rel="icon">; sama seperti tautanLogo().
     */
    public static function tautanFavicon(): ?string
    {
        return static::tautanBerkas('favicon_path');
    }

    public static function tautanBerkas(string $kunci): ?string
    {
        $nilai = trim((string) static::ambil($kunci, ''));

        if ($nilai === '') {
            return null;
        }

        if (str_starts_with($nilai, 'http://') || str_starts_with($nilai, 'https://')) {
            return $nilai;
        }

        $storage = app(\App\Services\StorageService::class);

        // Object yang ternyata tidak ada di bucket (bucket di-reset, berkas lama belum dipindah,
        // kolom menunjuk path sisa) tidak boleh menghasilkan <link rel="icon"> mati. Keberadaan
        // object cukup diperiksa sekali tiap 5 menit; bila tidak ada, kembalikan null supaya
        // layout memakai berkas bawaan template.
        $ada = \Illuminate\Support\Facades\Cache::remember('berkas-ada:' . $nilai, 300, function () use ($storage, $nilai) {
            return $storage->exists($nilai);
        });

        if (!$ada) {
            return null;
        }

        return $storage->getTemporaryUrl($nilai);
    }
}
