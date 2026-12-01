<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    /**
     * Semua upload aplikasi melewati App\Services\StorageService yang membaca disk
     * config('filesystems.upload') (bawaan "minio" = bucket produksi KORMI). Tanpa fake
     * global, test yang menyentuh Livewire upload akan menulis object sungguhan ke bucket
     * tersebut. setUp menukar setiap disk ber-driver "s3" (minio, s3, dan disk upload aktif)
     * dengan fake lokal di storage/framework/testing/disks, jadi suite tidak pernah menyentuh
     * bucket produksi.
     *
     * Set `protected bool $fakeUploadDisk = false;` pada kelas test bila memang perlu
     * memverifikasi bucket asli (mis. uji manual tanda tangan URL S3).
     */
    protected bool $fakeUploadDisk = true;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->fakeUploadDisk) {
            return;
        }

        $diskAktif = (string) config('filesystems.upload', 'minio');

        foreach (array_unique([$diskAktif, 'minio', 's3']) as $disk) {
            // Hanya disk ber-driver s3 yang ditukar dengan fake. Disk "local" dibiarkan apa
            // adanya karena Livewire memakai disk itu untuk menstaging berkas upload sebelum
            // dipindahkan; memfakenya akan merusak seluruh test ->set('field', UploadedFile).
            if ($disk !== '' && ($this->app['config']->get("filesystems.disks.$disk.driver") === 's3')) {
                Storage::fake($disk);
            }
        }
    }
}
