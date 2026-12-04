<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Upload Disk
    |--------------------------------------------------------------------------
    |
    | Disk khusus untuk menyimpan hasil upload aplikasi (gambar & dokumen).
    | Dipakai oleh App\Services\StorageService sebagai satu gerbang penyimpanan
    | bagi semua menu. Bawaannya "minio" agar lingkungan yang belum mengenal
    | variabel ini berperilaku persis seperti sebelumnya. Isi STORAGE_UPLOAD_DISK
    | dengan "s3" untuk AWS S3 / Cloudflare R2, atau "local" saat menguji tanpa
    | bucket. Catatan: staging file Livewire tetap memakai disk "local"
    | (config/livewire.php) dan tidak mengikuti nilai ini.
    |
    */

    'upload' => env('STORAGE_UPLOAD_DISK', 'minio'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        'minio' => [
            'driver' => 's3',
            // Sengaja TANPA nilai bawaan (dulu 'minioadmin'/'kormi'/'http://localhost:9000'):
            // default senyap membuat lingkungan produksi diam-diam menunjuk ke MinIO lokal,
            // lalu gagal dengan 500 yang membingungkan. StorageService::pastikanDiskSiapTulis()
            // sekarang menolak lebih awal dengan pesan Indonesia yang menyebut butir .env
            // yang kosong, dan .env.example menyediakan placeholder kosong untuk diisi.
            'key' => env('MINIO_KEY'),
            'secret' => env('MINIO_SECRET'),
            'region' => env('MINIO_REGION'),
            'bucket' => env('MINIO_BUCKET'),
            'url' => env('MINIO_URL'),
            'endpoint' => env('MINIO_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
            'visibility' => 'private',
            // Batas waktu wajib: tanpa ini permintaan ke host yang tidak menjawab
            // menunggu sampai cURL menyerah (menit), dan karena session driver file
            // mengunci satu sesi per pengguna, seluruh halaman admin ikut membeku.
            'connect_timeout' => (float) env('STORAGE_CONNECT_TIMEOUT', 3),
            'timeout' => (float) env('STORAGE_TIMEOUT', 15),
            'retries' => [
                'max_attempts' => (int) env('STORAGE_MAX_ATTEMPTS', 2),
                'mode' => 'standard',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
