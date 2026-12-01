<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Garda regresi RC-3 (HTTP 413 pada unggahan >±12 MB di kormibdg.id).
 *
 * Rantai plafon yang harus tetap utuh, dari dalam ke luar:
 *
 *   aturan menu 50 MB -> staging Livewire max:51200 -> upload_max_filesize 60M
 *     -> post_max_size 64M -> client_max_body_size 100M
 *
 * Angka-angka itu hidup di EMPAT file berbeda dan tidak ada satu pun yang dibaca
 * dari file lain, jadi mereka bisa bergeser sendiri. Itu sudah terjadi sekali:
 * Dockerfile menulis upload_max_filesize/post_max_size = 100M sementara
 * public/.user.ini menahan 12M/13M, dan karena keduanya PHP_INI_PER_DIR maka
 * nilai per-direktori yang menang. Gejalanya terukur: body 13.700.000 byte
 * dibuang Illuminate\Http\Middleware\ValidatePostSize (HTTP 413) padahal aturan
 * memvalidasi 50 MB.
 *
 * Test ini tanpa DB dan tanpa binary: ia membaca file sumber apa adanya, meniru
 * cara tests/Unit/NginxSpoolConfigTest.php menjaga sisi nginx. Bila suatu hari
 * aturan menu naik di atas plafon PHP (atau plafon PHP turun), test inilah yang
 * gagal — bukan pengguna di /admin/undangan.
 */
class PlafonTransportPhpUnggahanTest extends TestCase
{
    private const USER_INI = 'public/.user.ini';

    private const NGINX_CONF = 'docker/nginx.conf';

    private const DOCKERFILE = 'Dockerfile';

    private const LIVEWIRE_CONFIG = 'config/livewire.php';

    /** Akar yang dipindai untuk aturan max: (menutup app/Livewire/** dan sumber lain). */
    private const ARAH_SUMBER = 'app';

    /**
     * Penanda bahwa sebuah `max:N` adalah aturan UKURAN BERKAS (satuan KB), bukan
     * panjang teks. Aturan ukuran selalu berdampingan dengan file/image/mimes; tanpa
     * penanda ini `'nama' => 'max:150'` akan ikut dibaca sebagai plafon 150 KB.
     */
    private const PENANDA_UKUAN_BERKAS = ['file', 'image', 'mimes', 'mimeTypes', 'uploaded'];

    /** Klaim plafon staging lama yang tidak boleh tersisa di komentar .user.ini. */
    private const KLAIM_KEDALUWARSA = ['12 MB', '12MB', 'max:12288'];

    private string $root = '';

    /** Isi public/.user.ini apa adanya (blok komentarnya ikut diperiksa). */
    private string $userIniRaw = '';

    /** public/.user.ini tanpa baris komentar, agar direktif tidak terbaca dari teks penjelasan. */
    private string $userIniKonf = '';

    private string $nginxKonf = '';

    private string $dockerfile = '';

    private string $livewireConfig = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);

        $this->assertFileExists(
            $this->path(self::USER_INI),
            self::USER_INI.' hilang. File ini justru yang menentukan plafon PHP di container (PHP_INI_PER_DIR menimpa conf.d yang ditulis Dockerfile) dan satu-satunya plafon untuk surface FPM/CGI non-Docker yang menjalankan public/index.php langsung, misalnya shared hosting. Herd dan `php artisan serve` memang tidak membacanya — lihat komentar file sebelum mempertimbangkan menghapusnya.'
        );

        $this->userIniRaw = (string) file_get_contents($this->path(self::USER_INI));
        // Komentar PHP_INI dimulai ";" (tanda "#" juga diterima), keduanya dibuang untuk pencocokan direktif.
        $this->userIniKonf = (string) preg_replace('/^[ \t]*[;#][^\r\n]*\R/m', '', $this->userIniRaw);
        $this->nginxKonf = (string) preg_replace('/[ \t]*#[^\r\n]*/m', '', (string) file_get_contents($this->path(self::NGINX_CONF)));
        $this->dockerfile = (string) file_get_contents($this->path(self::DOCKERFILE));
        $this->livewireConfig = (string) file_get_contents($this->path(self::LIVEWIRE_CONFIG));
    }

    /**
     * Setiap kunci transport harus benar-benar dinyatakan. Kalau salah satu hilang,
     * nilainya jatuh ke bawaan php.ini pada image resmi (2M/8M) dan unggahan besar
     * kembali ditolak tanpa satu pun pesan dari aplikasi.
     */
    public function test_user_ini_memuat_seluruh_kunci_transport(): void
    {
        foreach (['upload_max_filesize', 'post_max_size', 'memory_limit', 'max_execution_time', 'max_input_time'] as $kunci) {
            $this->assertNotSame('', $this->userIni($kunci), "Direktif {$kunci} tidak ada di ".self::USER_INI.'.');
        }

        $this->assertDoesNotMatchRegularExpression(
            '/^\s*\[/m',
            $this->userIniRaw,
            self::USER_INI.' tidak boleh memakai [section]: file ini dibaca sebagai php.ini per-direktori, bukan php-fpm pool.conf.'
        );
    }

    /**
     * Bentuk nilai diperiksa: satu tanda "=" hilang atau nilai tertinggal kutip, dan
     * direktifnya berhenti berarti apa-apa tanpa menimbulkan error.
     */
    public function test_direktif_ukuran_berbentuk_angka_satuan(): void
    {
        foreach (['upload_max_filesize', 'post_max_size', 'memory_limit'] as $kunci) {
            $this->assertMatchesRegularExpression(
                '/^\d+[KMGkmg]?$/',
                $this->userIni($kunci),
                sprintf('%s = "%s" bukan ukuran yang bisa dihitung (contoh sah: 60M).', $kunci, $this->userIni($kunci))
            );
        }
    }

    /**
     * Konversi satuan diuji terpisah. post_max_size adalah ambang CONTENT_LENGTH yang
     * dipakai ValidatePostSize, jadi menafsirkan "M" sebagai 1000 sudah cukup untuk
     * membuat guard ini membandingkan angka yang salah.
     */
    public function test_matematika_satuan_sesuai_perilaku_php(): void
    {
        $this->assertSame(67108864, $this->toBytes('64M'), '64M harus 64 x 1048576 byte.');
        $this->assertSame(62914560, $this->toBytes('60M'), '60M harus 60 x 1048576 byte.');
        $this->assertSame(52428800, 51200 * 1024, 'max:51200 (KB) harus 52.428.800 byte.');

        // Ambang yang benar-benar terukur di produksi waktu post_max_size masih 13M:
        // 13.600.000 B lolos (419), 13.700.000 B ditolak (413).
        $ambangLama = $this->toBytes('13M');
        $this->assertSame(13631488, $ambangLama);
        $this->assertGreaterThan(13600000, $ambangLama, 'Model satuan tidak cocok dengan ambang terukur 13.600.000 B yang lolos.');
        $this->assertLessThan(13700000, $ambangLama, 'Model satuan tidak cocok dengan ambang terukur 13.700.000 B yang ditolak.');

        // Nilai di file harus sama dengan angka yang didokumentasikan di rantai atas.
        $this->assertSame(62914560, $this->toBytes($this->userIni('upload_max_filesize')));
        $this->assertSame(67108864, $this->toBytes($this->userIni('post_max_size')));
        $this->assertGreaterThan(52428800, $this->toBytes($this->userIni('upload_max_filesize')), 'upload_max_filesize harus memberi ruang di atas berkas 50 MB.');
    }

    /**
     * (i) Plafon PHP harus menutupi aturan ukuran berkas TERBESAR di aplikasi.
     * Angkanya hasil scan, bukan "50" yang di-hardcode: kalau besok ada menu yang
     * mengizinkan 80 MB, guard inilah yang menagih .user.ini.
     */
    public function test_upload_max_filesize_menutup_aturan_ukuran_terbesar_di_app(): void
    {
        $terbesar = $this->aturanUkuranBerkasTerbesar();

        $this->assertGreaterThan(
            0,
            $terbesar['kb'],
            'Scanner tidak menemukan aturan max: ukuran berkas apa pun di '.self::ARAH_SUMBER.'. Assertion tanpa hasil bukan kelulusan — periksa penanda '.implode('/', self::PENANDA_UKUAN_BERKAS).'.'
        );

        $plafon = $this->toBytes($this->userIni('upload_max_filesize'));
        $butuh = $terbesar['kb'] * 1024;

        $this->assertGreaterThanOrEqual(
            $butuh,
            $plafon,
            sprintf(
                'upload_max_filesize = %s (%d B) lebih kecil dari aturan ukuran terbesar max:%d KB (%d B) pada %s. Berkas sebesar itu dibuang PHP sebelum komponen sempat memvalidasi, jadi pengguna tidak melihat pesan Indonesia.',
                $this->userIni('upload_max_filesize'),
                $plafon,
                $terbesar['kb'],
                $butuh,
                implode(', ', $terbesar['sumber'])
            )
        );
    }

    /**
     * (ii) post_max_size mengukur BODY, bukan berkas: multipart menambahkan boundary,
     * field pendamping, dan token CSRF di atas ukuran berkas. Overhead terukur ~145 B
     * untuk satu berkas, tapi form panjang dan multiple upload butuh lebih.
     */
    public function test_post_max_size_lebih_besar_dari_upload_max_filesize(): void
    {
        $upload = $this->toBytes($this->userIni('upload_max_filesize'));
        $post = $this->toBytes($this->userIni('post_max_size'));

        $this->assertGreaterThan($upload, $post, sprintf(
            'post_max_size = %s harus di atas upload_max_filesize = %s; body multipart selalu lebih besar dari berkasnya sendiri.',
            $this->userIni('post_max_size'),
            $this->userIni('upload_max_filesize')
        ));

        $this->assertGreaterThanOrEqual(1048576, $post - $upload, 'Selisih post_max_size terhadap upload_max_filesize kurang dari 1 MB: overhead multipart bisa memakan selisihnya.');
    }

    /**
     * (iii) client_max_body_size harus tetap LEBIH BESAR dari post_max_size. Kalau
     * nginx yang menang, penolakannya halaman 413 HTML mentah dari nginx yang tidak
     * pernah dibaca Livewire — persis cacat yang sedang diobati RC-3.
     */
    public function test_plafon_php_di_bawah_client_max_body_size_nginx(): void
    {
        $nginx = $this->clientMaxBodySize();

        $this->assertNotEmpty($nginx['semua'], 'client_max_body_size tidak ditemukan di '.self::NGINX_CONF.'.');

        $post = $this->toBytes($this->userIni('post_max_size'));
        $upload = $this->toBytes($this->userIni('upload_max_filesize'));

        $this->assertLessThan($nginx['paling_ketat'], $post, sprintf(
            'post_max_size = %s (%d B) harus < client_max_body_size terketat (%d B di %s). Bila nginx lebih dulu menolak, responsnya HTML 413 mentah dan pesan Indonesia tidak pernah muncul.',
            $this->userIni('post_max_size'),
            $post,
            $nginx['paling_ketat'],
            self::NGINX_CONF
        ));

        $this->assertLessThan($nginx['paling_ketat'], $upload, 'upload_max_filesize juga harus di bawah client_max_body_size agar penolakan ukuran terjadi di sisi aplikasi.');
    }

    /**
     * Berkas yang lebih besar dari post_max_size masih harus melewati nginx supaya
     * aplikasi bisa menafsirkannya. Jarak antara post_max_size dan client_max_body_size
     * adalah wilayah tempat pesan Indonesia berlaku.
     */
    public function test_ada_jendela_penolakan_sisi_aplikasi(): void
    {
        $post = $this->toBytes($this->userIni('post_max_size'));
        $nginx = $this->clientMaxBodySize()['paling_ketat'];

        $this->assertGreaterThan(
            0,
            $nginx - $post,
            'post_max_size sama besar dengan client_max_body_size: tidak ada ruang penolakan oleh aplikasi, semua yang kebesaran dibuang nginx.'
        );
    }

    /**
     * Plafon staging Livewire adalah angka yang benar-benar dipakai
     * /livewire/upload-file (FileUploadConfiguration::rules()). Bila staging lebih
     * besar dari upload_max_filesize, berkas lolos validator staging lalu mati di
     * transport PHP — kegagalan yang tidak bisa ditampilkan sebagai error validasi.
     */
    public function test_upload_max_filesize_menutup_plafon_staging_livewire(): void
    {
        $staging = $this->stagingRulesMaxKB();

        $this->assertGreaterThan(0, $staging['kb'], 'max: pada temporary_file_upload.rules tidak terbaca dari '.self::LIVEWIRE_CONFIG.'. Periksa pola pengucapan baris rules (komentar pada baris yang sama harus diabaikan).');

        $plafon = $this->toBytes($this->userIni('upload_max_filesize'));

        $this->assertLessThanOrEqual($plafon, $staging['kb'] * 1024, sprintf(
            'Staging Livewire membolehkan max:%d KB (%d B) pada %s baris %d, tetapi upload_max_filesize hanya %s (%d B).',
            $staging['kb'],
            $staging['kb'] * 1024,
            self::LIVEWIRE_CONFIG,
            $staging['baris'],
            $this->userIni('upload_max_filesize'),
            $plafon
        ));
    }

    /**
     * public/.user.ini adalah plafon PHP yang benar-benar berlaku di container, jadi
     * isinya harus menjelaskan rantai yang benar — bukan lagi plafon staging lama.
     */
    public function test_komentar_user_ini_tidak_mengklaim_angka_kedaluwarsa(): void
    {
        $komentar = '';

        foreach (preg_split('/\R/', $this->userIniRaw) ?: [] as $baris) {
            if (preg_match('/^\s*[;#]/', $baris)) {
                $komentar .= $baris."\n";
            }
        }

        $this->assertNotSame('', $komentar, self::USER_INI.' kehilangan blok komentar penjelas sama sekali.');

        foreach (self::KLAIM_KEDALUWARSA as $klaim) {
            $this->assertStringNotContainsString($klaim, $komentar, "Komentar masih menyebut \"{$klaim}\" — plafon staging tidak lagi sebesar itu, dan angka inilah yang membuat orang salah mendiagnosis 413.");
        }

        $this->assertStringContainsString('client_max_body_size', $komentar, 'Komentar harus menyebut client_max_body_size: rantai nginx -> PHP -> aturan menu adalah bagian dari keputusan RC-3.');
        $this->assertStringContainsString(self::LIVEWIRE_CONFIG, $komentar, 'Komentar harus menyebut config/livewire.php agar plafon staging tidak dilupakan saat naikkan angka di sini.');
    }

    /**
     * Dulu Dockerfile dan .user.ini berbeda tanpa ada yang menyadari. Kunci yang sama
     * harus bernilai sama, dan plafon berkas di .user.ini tidak boleh melampaui nilai
     * Dockerfile (kalau sampai begitu, surface CLI/non-FPM memakai angka berbeda).
     */
    public function test_nilai_user_ini_seirama_dengan_dockerfile(): void
    {
        $dockerfile = $this->dockerfilePhpValues();

        $this->assertNotEmpty($dockerfile, 'Blok conf.d/custom.ini tidak terbaca dari '.self::DOCKERFILE.'. Periksa pola echo pada RUN.');

        foreach (['memory_limit', 'max_execution_time'] as $kunci) {
            $this->assertArrayHasKey($kunci, $dockerfile, "Dockerfile tidak lagi menyetel {$kunci}; sinkronkan test ini dengan Dockerfile.");
            $this->assertSame($dockerfile[$kunci], $this->userIni($kunci), sprintf(
                '%s berbeda: Dockerfile %s, public/.user.ini %s. Yang berlaku di PHP-FPM adalah .user.ini, jadi perbedaan ini sunyi sampai ada yang mengira Dockerfile yang menentukan.',
                $kunci,
                $dockerfile[$kunci],
                $this->userIni($kunci)
            ));
        }

        foreach (['upload_max_filesize', 'post_max_size'] as $kunci) {
            $this->assertLessThanOrEqual($this->toBytes($dockerfile[$kunci]), $this->toBytes($this->userIni($kunci)), sprintf(
                '%s di public/.user.ini (%s) melampaui nilai Dockerfile (%s): request CLI/worker akan mendapat plafon lebih kecil daripada request FPM.',
                $kunci,
                $this->userIni($kunci),
                $dockerfile[$kunci]
            ));
        }

        $this->assertGreaterThanOrEqual(
            (int) $this->userIni('max_execution_time'),
            (int) $this->userIni('max_input_time'),
            'max_input_time sebaiknya tidak lebih kecil dari max_execution_time: fase parsing input dihitung dalam umur request.'
        );
    }

    // ----------------------------------------------------------------------------------
    // Helper
    // ----------------------------------------------------------------------------------

    private function path(string $relative): string
    {
        return $this->root.'/'.$relative;
    }

    /** Nilai mentah sebuah direktif di public/.user.ini; string kosong bila tidak ada. */
    private function userIni(string $kunci): string
    {
        if (preg_match('/^\s*'.preg_quote($kunci, '/').'\s*=\s*([^\r\n;]*)/m', $this->userIniKonf, $cocok)) {
            return trim($cocok[1]);
        }

        return '';
    }

    /** Satuan ukuran PHP: K/M/G berbasis 1024, sama seperti yang dipakai ValidatePostSize. */
    private function toBytes(string $value): int
    {
        $value = strtolower(trim($value));
        $pengali = match (true) {
            str_ends_with($value, 'g') => 1024 ** 3,
            str_ends_with($value, 'm') => 1024 ** 2,
            str_ends_with($value, 'k') => 1024,
            default => 1,
        };

        return ((int) (float) rtrim($value, 'gmk')) * $pengali;
    }

    /**
     * Semua nilai client_max_body_size di docker/nginx.conf. Yang dipakai untuk
     * perbandingan adalah yang PALING KETAT: direktif di blok server/location menang
     * atas nilai konteks http, jadi guard tidak boleh percaya baris pertama.
     *
     * @return array{semua: array<int, int>, paling_ketat: int}
     */
    private function clientMaxBodySize(): array
    {
        $semua = [];

        if (preg_match_all('/client_max_body_size\s+(\S+)\s*;/i', $this->nginxKonf, $cocok)) {
            foreach ($cocok[1] as $nilai) {
                $byte = $this->toBytes($nilai);

                if ($byte > 0) {
                    $semua[] = $byte;
                }
            }
        }

        return ['semua' => $semua, 'paling_ketat' => $semua ? min($semua) : 0];
    }

    /**
     * Nilai PHP yang ditulis Dockerfile ke /usr/local/etc/php/conf.d/custom.ini lewat
     * baris `echo 'kunci = nilai';` di dalam RUN { ... }.
     *
     * @return array<string, string>
     */
    private function dockerfilePhpValues(): array
    {
        $blok = [];

        if (preg_match("/RUN\s*\{(?P<isi>[^}]*)\}\s*>[^\r\n]*conf\.d\/custom\.ini/s", $this->dockerfile, $cocok)) {
            if (preg_match_all("/echo\s+'([^']*)'/", $cocok['isi'], $echo)) {
                foreach ($echo[1] as $baris) {
                    if (str_contains($baris, '=')) {
                        [$kunci, $nilai] = array_map('trim', explode('=', $baris, 2));
                        $blok[$kunci] = $nilai;
                    }
                }
            }
        }

        return $blok;
    }

    /**
     * max: pada temporary_file_upload.rules. Hanya baris direktif yang dibaca, dan
     * komentar sebarisnya dibuang, supaya contoh bawaan (max:12288 pada komentar
     * "| Default:") tidak dianggap plafon yang berlaku.
     *
     * @return array{kb: int, baris: int}
     */
    private function stagingRulesMaxKB(): array
    {
        $awal = strpos($this->livewireConfig, "'temporary_file_upload'");

        if ($awal === false) {
            return ['kb' => 0, 'baris' => 0];
        }

        if (preg_match("/^\s*'rules'\s*=>.*$/m", substr($this->livewireConfig, $awal), $cocok)) {
            $baris = preg_replace('/\/\/.*$/', '', $cocok[0]) ?? '';
            $posisi = strpos($this->livewireConfig, $cocok[0], $awal);

            if (preg_match('/max:(\d+)/', $baris, $m)) {
                return [
                    'kb' => (int) $m[1],
                    'baris' => $posisi === false ? 0 : substr_count(substr($this->livewireConfig, 0, $posisi), "\n") + 1,
                ];
            }
        }

        return ['kb' => 0, 'baris' => 0];
    }

    /**
     * Aturan ukuran berkas terbesar di seluruh app/ (satuan KB, sama seperti `max:`
     * validator Laravel), berikut lokasi file:baris supaya pesan gagal actionable.
     *
     * @return array{kb: int, sumber: array<int, string>}
     */
    private function aturanUkuranBerkasTerbesar(): array
    {
        $terbesar = 0;
        $sumber = [];
        $penanda = implode('|', self::PENANDA_UKUAN_BERKAS);

        $iterasi = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path(self::ARAH_SUMBER), FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterasi as $berkas) {
            if (! $berkas->isFile() || $berkas->getExtension() !== 'php') {
                continue;
            }

            $isi = (string) file_get_contents($berkas->getPathname());

            if (! preg_match_all('/max:(\d+)/', $isi, $cocok, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($cocok[1] as $hit) {
                $kb = (int) $hit[0];

                if ($kb < $terbesar) {
                    continue;
                }

                // Jendela di kiri aturan: penanda (file/image/mimes) hampir selalu
                // muncul pada rule string yang sama, contoh 'nullable|file|max:10240'.
                $jendela = substr($isi, max(0, $hit[1] - 260), 300);

                if (! preg_match('/\b('.$penanda.')\b/i', $jendela)) {
                    continue;
                }

                $lokasi = str_replace($this->root.'/', '', $berkas->getPathname())
                    .':'.(substr_count(substr($isi, 0, $hit[1]), "\n") + 1);

                if ($kb > $terbesar) {
                    $terbesar = $kb;
                    $sumber = [$lokasi];
                } else {
                    $sumber[] = $lokasi;
                }
            }
        }

        return ['kb' => $terbesar, 'sumber' => $sumber];
    }
}
