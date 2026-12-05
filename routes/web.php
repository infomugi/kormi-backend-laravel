<?php

use App\Http\Controllers\TokenCsrfController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes Modular Loader
|--------------------------------------------------------------------------
| Memuat rute Frontend (Portal Publik) dan Backend (Admin & CMS).
*/

// 1. Frontend Routes (Portal Publik)
require __DIR__ . '/frontend.php';

// 2. Backend Routes (Admin CMS Panel & Auth)
require __DIR__ . '/backend.php';

/*
|--------------------------------------------------------------------------
| Rute Lintas Area
|--------------------------------------------------------------------------
*/

/*
| Token CSRF terkini untuk JavaScript (Livewire, fetch unggah foto konten).
| GET selalu dibebaskan VerifyCsrfToken, dan grup "web" sudah menyediakan
| sesinya, jadi rute ini tetap berfungsi untuk tamu maupun admin.
| Controller (bukan closure): php artisan route:cache menolak closure.
*/
Route::get('/token-csrf', [TokenCsrfController::class, 'ambil'])->name('token.csrf');
