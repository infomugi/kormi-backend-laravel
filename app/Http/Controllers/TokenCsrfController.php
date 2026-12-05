<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sumber token CSRF hidup untuk permintaan bawaan JavaScript.
 *
 * Token CSRF melekat pada sesi, tetapi halaman hanya mencetaknya sekali ke
 * <meta name="csrf-token">. Kalau sesi berganti tanpa halaman dimuat ulang
 * (kedaluwarsa karena dibiarkan terbuka, login di tab lain, atau redeploy yang
 * menghapus penyimpanan sesi), Livewire tetap mengirim token lama dan setiap
 * POST dijawab 419 — form terlihat macet tanpa pesan.
 *
 * Rute ini mengembalikan token sesi *pemanggil sendiri*, sehingga klien bisa
 * menyinkronkan meta tag tanpa memuat ulang halaman. Tidak ada token milik
 * pengguna lain yang bisa dibaca: identitas sesi datang dari cookie pemanggil.
 */
class TokenCsrfController extends Controller
{
    /**
     * GET /token-csrf
     */
    public function ambil(Request $request): JsonResponse
    {
        return response()->json([
            'token' => $request->session()->token(),
        ]);
    }
}
