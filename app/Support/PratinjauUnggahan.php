<?php

namespace App\Support;

/**
 * Pratinjau berkas upload sementara Livewire di sisi blade.
 *
 * `TemporaryUploadedFile::temporaryUrl()` melempar
 * `Livewire\Features\SupportFileUploads\FileNotPreviewableException` untuk ekstensi di luar
 * `config('livewire.temporary_file_upload.preview_mimes')` (mis. favicon `.ico` sebelum
 * entri itu ada). Karena pemanggilan itu terjadi di dalam `render()` blade, satu berkas yang
 * tidak bisa dipratinjau sempat menjatuhkan seluruh halaman admin dengan HTTP 500.
 *
 * Semua blade pemanggil pratinjau memakai helper ini: bila null, tampilan fallback
 * menampilkan nama + ukuran berkas, bukan gambar rusak.
 */
class PratinjauUnggahan
{
    /**
     * URL pratinjau bertanda tangan pendek, atau null bila berkas tidak bisa dipratinjau.
     *
     * @param  mixed  $upload  TemporaryFileUpload/TemporaryUploadedFile dari properti Livewire
     */
    public static function url($upload): ?string
    {
        if (!$upload) {
            return null;
        }

        try {
            if (!method_exists($upload, 'isPreviewable') || !$upload->isPreviewable()) {
                return null;
            }

            return $upload->temporaryUrl() ?: null;
        } catch (\Throwable) {
            // Jangan pernah menjatuhkan halaman hanya karena pratinjau gagal.
            return null;
        }
    }

    /**
     * Label fallback: nama berkas asli, aman untuk dicetak di blade.
     */
    public static function nama($upload, string $bawaan = 'Berkas terpilih'): string
    {
        if (!$upload) {
            return $bawaan;
        }

        try {
            $nama = method_exists($upload, 'getClientOriginalName')
                ? (string) $upload->getClientOriginalName()
                : '';

            return $nama !== '' ? $nama : $bawaan;
        } catch (\Throwable) {
            return $bawaan;
        }
    }

    /**
     * Ukuran berkas untuk label, untuk baris "nama berkas • 12,3 KB".
     * Satuan mengikuti besar berkas supaya berkas kecil tidak tampil sebagai "0,0 KB".
     */
    public static function ukuran($upload): ?string
    {
        try {
            $byte = $upload ? (int) $upload->getSize() : 0;

            if ($byte <= 0) {
                return null;
            }

            if ($byte < 1024) {
                return $byte . ' B';
            }

            if ($byte < 1024 * 1024) {
                return number_format($byte / 1024, 1, ',', '.') . ' KB';
            }

            return number_format($byte / (1024 * 1024), 1, ',', '.') . ' MB';
        } catch (\Throwable) {
            return null;
        }
    }
}
