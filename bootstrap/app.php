<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->web(append: [
            \App\Http\Middleware\CatatAktivitasPengguna::class,
        ]);
        $middleware->alias([
            'peran' => \App\Http\Middleware\CekPeran::class,
            'arahkan.mobile' => \App\Http\Middleware\ArahkanPerangkatMobile::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Token CSRF mati bukan alasan membuang halaman "Page Expired" ke klien
        // JavaScript: balasan HTML tidak bisa dibaca Livewire/fetch, jadi pengguna
        // hanya melihat form yang diam-diam berhenti menyimpan. Token sesi terkini
        // ikut dikirim supaya klien bisa menyinkronkan <meta name="csrf-token"> lalu
        // mengirim ulang tanpa kehilangan isian. Permintaan form biasa (Accept:
        // text/html) tetap mendapat halaman 419.
        //
        // 419 ditangkap lewat HttpException, bukan TokenMismatchException:
        // Handler::prepareException() sudah membungkus TokenMismatchException
        // menjadi HttpException(419) sebelum renderViaCallbacks() dijalankan, jadi
        // callback bertipe TokenMismatchException tidak pernah terpanggil.
        // Perilaku itu dijaga tests/Feature/PemulihanSesiCsrfTest.php.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => 'Sesi halaman berakhir. Token CSRF terbaru dikirim ulang, silakan simpan kembali.',
                'csrf_token' => $request->hasSession() ? $request->session()->token() : null,
            ], 419);
        });
    })->create();
