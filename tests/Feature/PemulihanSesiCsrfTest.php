<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Tests\TestCase;

/**
 * Penjaga pemulihan 419 (CSRF token mismatch) di production.
 *
 * Token CSRF dibekukan di <meta name="csrf-token"> saat halaman dimuat, sedangkan
 * sesinya bisa berganti tanpa reload: kedaluwarsa karena tab dibiarkan terbuka,
 * session()->regenerate() saat login di tab lain, atau penyimpanan sesi yang ikut
 * terhapus saat redeploy. Setiap Livewire commit lalu dijawab 419 dan form tampak
 * macet tanpa pesan. Yang dijaga test ini:
 *   1. GET /token-csrf adalah sumber token hidup milik sesi pemanggil;
 *   2. TokenMismatchException untuk permintaan JSON dijawab 419 + token terkini,
 *      sehingga klien bisa mengirim ulang dengan sukses. Renderer mendaftar
 *      HttpException, bukan TokenMismatchException, karena Handler::prepareException()
 *      sudah membungkusnya menjadi HttpException(419) sebelum callback dijalankan;
 *   3. Permintaan form biasa (Accept: text/html) tetap mendapat halaman 419.
 */
class PemulihanSesiCsrfTest extends TestCase
{
    private function sesi(): \Illuminate\Session\Store
    {
        /** @var \Illuminate\Session\Store $store */
        $store = $this->app['session']->driver();
        $store->start();

        return $store;
    }

    /**
     * VerifyCsrfToken melompati pemeriksaan selama app berjalan sebagai test
     * (runningInConsole() && runningUnitTests()). "env" ditukar sebentar supaya
     * jalur produksi aslinya — bukan pintasan test — yang dieksekusi.
     */
    private function denganCsrfAktif(callable $uji): void
    {
        $envSemula = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $uji();
        } finally {
            $this->app['env'] = $envSemula;
        }
    }

    private function permintaanPost(string $accept, string $token): Request
    {
        $request = Request::create('/token-csrf', 'POST', ['_token' => $token]);
        $request->headers->set('Accept', $accept);
        $request->setLaravelSession($this->sesi());

        return $request;
    }

    public function test_endpoint_token_csrf_mengembalikan_token_sesi_terkini(): void
    {
        $token = $this->getJson('/token-csrf')->json('token');

        $this->assertNotEmpty($token, 'Endpoint harus mengembalikan token CSRF sesi.');
        $this->assertSame($this->sesi()->token(), $token);

        // Token tidak boleh berganti-ganti setiap permintaan: klien memakainya
        // berulang kali sampai sesi benar-benar berganti.
        $this->assertSame($token, $this->getJson('/token-csrf')->json('token'));
    }

    public function test_permintaan_json_dengan_token_basi_menerima_token_terkini(): void
    {
        $this->denganCsrfAktif(function () {
            $middleware = $this->app->make(ValidateCsrfToken::class);
            $tokenSesi = $this->sesi()->token();
            $tokenBasi = str_repeat('x', 40);
            $this->assertNotSame($tokenSesi, $tokenBasi);

            $exception = null;

            try {
                $middleware->handle(
                    $this->permintaanPost('application/json', $tokenBasi),
                    fn () => response()->json(['lolos' => true])
                );
            } catch (TokenMismatchException $e) {
                $exception = $e;
            }

            $this->assertNotNull($exception, 'Token basi harus tetap ditolak VerifyCsrfToken.');

            $respon = $this->app->make(ExceptionHandler::class)
                ->render($this->permintaanPost('application/json', $tokenBasi), $exception);

            $this->assertSame(419, $respon->getStatusCode());
            $isi = json_decode($respon->getContent(), true);

            // Kalau token yang dikirim tidak bisa dipakai lagi, klien tidak punya
            // cara pulih tanpa reload — isi form hilang.
            $this->assertSame($tokenSesi, $isi['csrf_token'] ?? null);
            $this->assertNotEmpty($isi['message'] ?? null);
        });
    }

    public function test_token_hasil_kirim_ulang_diterima_verifycsrf_token(): void
    {
        $this->denganCsrfAktif(function () {
            $middleware = $this->app->make(ValidateCsrfToken::class);
            $tokenBasi = str_repeat('y', 40);
            $request = $this->permintaanPost('application/json', $tokenBasi);

            try {
                $middleware->handle($request, fn () => response()->json(['lolos' => true]));
                $this->fail('Token basi seharusnya melempar TokenMismatchException.');
            } catch (TokenMismatchException $e) {
                $respon = $this->app->make(ExceptionHandler::class)->render($request, $e);
                $tokenBaru = json_decode($respon->getContent(), true)['csrf_token'];

                $lolos = $middleware->handle(
                    $this->permintaanPost('application/json', $tokenBaru),
                    fn () => response()->json(['lolos' => true])
                );

                $this->assertTrue($lolos->isSuccessful());
            }
        });
    }

    public function test_permintaan_form_biasa_tetap_mendapat_halaman_419(): void
    {
        $this->denganCsrfAktif(function () {
            $middleware = $this->app->make(ValidateCsrfToken::class);
            $request = $this->permintaanPost('text/html', str_repeat('z', 40));

            try {
                $middleware->handle($request, fn () => response('lolos'));
                $this->fail('Token basi seharusnya melempar TokenMismatchException.');
            } catch (TokenMismatchException $e) {
                $respon = $this->app->make(ExceptionHandler::class)->render($request, $e);

                $this->assertSame(419, $respon->getStatusCode());
                $this->assertStringNotContainsString('application/json', $respon->headers->get('Content-Type') ?? '');
                $this->assertStringContainsString('Halaman Berakhir', $respon->getContent());
            }
        });
    }
}
