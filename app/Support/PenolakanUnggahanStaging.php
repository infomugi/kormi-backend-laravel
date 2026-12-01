<?php

namespace App\Support;

use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * Pesan penolakan unggahan sementara (staging) Livewire dalam bahasa Indonesia.
 *
 * Berkas yang dipilih pengguna dikirim ke endpoint staging Livewire SEBELUM properti
 * komponen terisi. Penolakannya lahir di FileUploadController::validateAndStore() lewat
 * `Validator::make(['files' => $files], ['files.*' => FileUploadConfiguration::rules()])`,
 * lalu WithFileUploads::_uploadErrored menukar string "files.0" pada body 422 dengan nama
 * properti dan melempar pesan bawaan validator, misalnya:
 * "The uploadBerkas field must not be greater than 51200 kilobytes." Kunci propertinya
 * sudah benar (jadi blok `@error($name)` di x-form.file-upload ikut terisi), tetapi kalimat
 * dan nama properti mentahnya tidak pernah dilihat pengguna di formulir mana pun.
 *
 * Komponen yang plafon upload-nya menyentuh batas staging meng-override _uploadErrored dan
 * memakai kelas ini supaya alasan penolakan terbaca. Plafon dibaca dari konfigurasi Livewire
 * (bukan angka tetap) agar pesan tidak bisa berbohong kalau suatu saat batasnya diubah.
 */
class PenolakanUnggahanStaging
{
    /**
     * Batas ukuran staging yang benar-benar aktif, dalam kilobyte.
     * Nol bila rules() staging tidak memuat direktif max:.
     */
    public static function plafonKB(): int
    {
        foreach ((array) FileUploadConfiguration::rules() as $rule) {
            if (preg_match('/^max:(\d+)$/i', trim((string) $rule), $m)) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    /** Plafon staging dalam MB (dibulatkan ke bawah) untuk teks UI dan penjaga sisi klien. */
    public static function plafonMB(): int
    {
        return (int) floor(static::plafonKB() / 1024);
    }

    /**
     * Kalimat Indonesia untuk satu kegagalan staging.
     *
     * Pembeda "kebesaran" adalah angka plafon staging di dalam pesan validator: parameter
     * :value selalu dicetak apa adanya apa pun bahasanya, sedangkan aturan file/required
     * tidak pernah memuat angka itu. Jadi pencocokan tidak bergantung pada kata bahasa Inggris.
     *
     * @param  int|null  $plafonMB  batas yang boleh disebut ke pengguna; null = plafon staging
     */
    public static function pesan(?string $errorsInJson, ?int $plafonMB = null): string
    {
        $plafonKB = (string) static::plafonKB();

        foreach (static::pesanMentah($errorsInJson) as $pesan) {
            if ($plafonKB !== '0' && str_contains($pesan, $plafonKB)) {
                return static::pesanUkuran($plafonMB);
            }
        }

        return 'Berkas belum berhasil diunggah ke server. Silakan coba lagi, atau pilih berkas lain.';
    }

    /** Kalimat penolakan karena ukuran; tanpa argumen, batasnya diambil dari konfigurasi staging. */
    public static function pesanUkuran(?int $plafonMB = null): string
    {
        $mb = $plafonMB ?? static::plafonMB();
        $batas = $mb > 0 ? $mb.' MB' : max(static::plafonKB(), 1).' KB';

        return 'Ukuran berkas melebihi batas '.$batas
            .'. Perkecil berkas terlebih dahulu, lalu unggah kembali.';
    }

    /**
     * Ambil semua pesan mentah dari body 422 {"errors":{"files.0":["..."]}}.
     *
     * @return array<int, string>
     */
    public static function pesanMentah(?string $errorsInJson): array
    {
        if (! $errorsInJson) {
            return [];
        }

        $decoded = json_decode($errorsInJson, true);

        if (! is_array($decoded) || ! isset($decoded['errors']) || ! is_array($decoded['errors'])) {
            return [];
        }

        $pesan = [];

        foreach ($decoded['errors'] as $group) {
            foreach ((array) $group as $item) {
                if (is_string($item) && $item !== '') {
                    $pesan[] = $item;
                }
            }
        }

        return $pesan;
    }
}
