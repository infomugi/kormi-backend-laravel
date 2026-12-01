<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Garda regresi RC-1 (upload >±10 KB -> HTTP 500 di Docker/Coolify).
 *
 * DUA kegagalan berbeda yang dijaga test ini — jangan tertukar saat mendiagnosis:
 *
 *  1. HTTP 500 (gejala RC-1 di kormibdg.id). Worker nginx menulis body yang
 *     melebihi client_body_buffer_size ke direktori spool. Berkas yang ditolak
 *     produksi adalah `open() "/var/lib/nginx/tmp/client_body/000000000N"
 *     failed (13: Permission denied)` — errno 13 pada OPEN di dalam direktori,
 *     BUKAN kegagalan mkdir pada leaf. Penyebabnya mode/kepemilikan leaf dan
 *     induknya (`/var/lib/nginx/tmp` = 0700 nginx:nginx dari aports), sehingga
 *     traversal atau tulis ditolak. Yang menyembuhkan: chown ke user worker +
 *     chmod pada leaf dan induknya.
 *  2. nginx GAGAL START. nginx membuat direktori spool untuk SEMUA path yang
 *     terdaftar di cycle->paths — termasuk uwsgi/scgi hasil compile Alpine yang
 *     tidak pernah kita tulis di config — dan hanya men-chown/men-chmod leaf
 *     (mode 0700), tidak pernah induknya. Bila induk tidak bisa ditulis uid yang
 *     menjalankan worker: `nginx: [emerg] mkdir() "/var/lib/nginx/tmp/uwsgi"
 *     failed (13: Permission denied)`. Terverifikasi dengan nginx -t pada induk
 *     ber-mode 0500. Karena itu /var/lib/nginx/tmp sendiri harus world-writable
 *     (1777), bukan hanya tiga leaf yang ada di config.
 *
 * Test membaca file konfigurasi apa adanya (tanpa booting app atau DB) karena
 * kegagalan RC-1 terjadi di lapisan nginx/Docker, bukan di kode PHP: kalau salah
 * satu direktif/izin di bawah ini hilang, gejalanya kembali sunyi.
 */
class NginxSpoolConfigTest extends TestCase
{
    /**
     * Seluruh path spool yang dikenal nginx (nginx membuat direktorinya saat start
     * meskipun tidak dideklarasikan). Konstanta ini adalah daftar minimal: bila suatu
     * saat ada *_temp_path lain ditambahkan, ia wajib ikut dirawat.
     */
    private const TEMP_DIRECTIVES = ['client_body', 'fastcgi', 'proxy', 'uwsgi', 'scgi'];

    /** Direktori yang memakai level hash "1 2" (client_body memang tanpa level). */
    private const DIRECTIVES_BERLEVEL = ['fastcgi', 'proxy', 'uwsgi', 'scgi'];

    /** Induk semua path spool; mode bawaan aports = 0700 nginx:nginx. */
    private const TEMP_DIR = '/var/lib/nginx/tmp';

    /** Kakek dari path spool; mode bawaan aports = 0750 nginx:nginx. */
    private const NGINX_STATE_DIR = '/var/lib/nginx';

    /** Isi asli docker/nginx.conf, dipakai untuk memeriksa teks penjelasan. */
    private string $nginxRaw;

    /** docker/nginx.conf tanpa baris komentar, supaya pencocokan direktif tidak terbaca dari teks penjelasan. */
    private string $nginxConf;

    private string $dockerfile;

    /** Isi Dockerfile sebagai satu teks shell (sambungan baris digabung, komentar dibuang). */
    private string $shell;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);

        $this->nginxRaw = file_get_contents($root.'/docker/nginx.conf');
        $this->nginxConf = preg_replace('/[ \t]*#[^\r\n]*/m', '', $this->nginxRaw) ?? '';
        $this->dockerfile = file_get_contents($root.'/Dockerfile');
        $this->shell = $this->joinedShell($this->dockerfile);
    }

    /**
     * Setiap path spool harus dinyatakan eksplisit (bukan hanya default hasil compile
     * paket) dan berada di konteks http. Dockerfile memasang file ini ke
     * /etc/nginx/http.d/default.conf yang di-include Alpine di DALAM blok http {}
     * (aports main/nginx/nginx.conf:102), jadi "konteks http" berarti barisnya muncul
     * sebelum blok server { pertama.
     */
    public function test_semua_path_spool_dinyatakan_di_konteks_http(): void
    {
        $serverPos = strpos($this->nginxConf, 'server {');
        $this->assertIsInt($serverPos, 'Blok server {} tidak ditemukan di docker/nginx.conf.');

        $paths = $this->spoolPaths();

        foreach (self::TEMP_DIRECTIVES as $directive) {
            $this->assertArrayHasKey(
                $directive,
                $paths,
                "Direktif {$directive}_temp_path hilang dari docker/nginx.conf. nginx tetap membuat direktorinya saat start, jadi ia harus terdokumentasi dan ikut diberi izin oleh Dockerfile."
            );

            $position = strpos($this->nginxConf, $directive.'_temp_path');
            $this->assertLessThan(
                $serverPos,
                $position,
                "{$directive}_temp_path harus berada di konteks http (sebelum server {})."
            );
            $this->assertStringStartsWith(
                self::NGINX_STATE_DIR.'/',
                $paths[$directive]['path'],
                "Path {$directive}_temp_path harus berada di bawah ".self::NGINX_STATE_DIR.' agar cocok dengan user worker nginx Alpine.'
            );
        }
    }

    /**
     * Level hash dijaga karena dua alasan: struktur subdirektori default paket
     * (client_body = tanpa level, lainnya = "1 2") dan konsistensi pewarisan ke blok
     * anak — path yang sama dengan level berbeda di blok berbeda membuat nginx menolak
     * start: `the same path name "..." has the different levels than ...`.
     */
    public function test_level_spool_konsisten_dengan_default_nginx(): void
    {
        $paths = $this->spoolPaths();
        $this->assertArrayHasKey('client_body', $paths);
        $this->assertSame([], $paths['client_body']['levels'], 'client_body_temp_path seharusnya tanpa level (file spool langsung masuk ke direktorinya).');

        foreach (self::DIRECTIVES_BERLEVEL as $directive) {
            $this->assertArrayHasKey($directive, $paths, "Direktif {$directive}_temp_path tidak ditemukan.");
            $this->assertSame(
                ['1', '2'],
                $paths[$directive]['levels'],
                "Level pada {$directive}_temp_path berubah: default nginx adalah \"1 2\", dan menyimpang dari nilai blok induk hanya memicu error level saat ada deklarasi di blok anak."
            );
        }
    }

    /**
     * Satu nama direktori tidak boleh dideklarasikan dua kali, dan satu path tidak boleh
     * dipakai dua direktif. Teks error nyata (diukur dengan nginx -t pada 1.31.10):
     * dua deklarasi dalam satu blok -> `"client_body_temp_path" directive is duplicate`;
     * path sama + level beda antar blok -> `the same path name ... has the different
     * levels than ...`. Keduanya fatal saat start.
     */
    public function test_direktori_spool_dideklarasikan_tidak_berulang(): void
    {
        $paths = $this->spoolPaths();
        $this->assertNotEmpty($paths, 'Tidak ada satu pun direktif *_temp_path.');

        foreach ($paths as $directive => $entry) {
            $jumlah = preg_match_all('/(?<![_\w])'.preg_quote($directive, '/').'_temp_path\b/', $this->nginxConf, $m);
            $this->assertSame(1, $jumlah, "Direktif {$directive}_temp_path sebaiknya hanya dideklarasikan sekali.");
        }

        $nama = array_column($paths, 'path');
        $this->assertSame(array_unique($nama), $nama, 'Ada path spool yang sama dipakai lebih dari satu direktif.');
    }

    /**
     * `user` hanya valid di main context. File ini di-include di dalam http {},
     * jadi menaruhnya di sini membuat nginx gagal start.
     */
    public function test_direktif_user_tidak_ditaruh_di_file_http_d(): void
    {
        $this->assertDoesNotMatchRegularExpression('/^\s*user\s+\w+\s*;/m', $this->nginxConf);
    }

    /**
     * Buffer body harus cukup besar untuk payload Livewire (update komponen +
     * foto <= 1 MB hasil kompresi klien) supaya tidak selalu menyentuh disk, dan
     * tidak boleh melampaui langit-langit memori yang didokumentasikan.
     *
     * Rentang = angka yang tertulis di komentar docker/nginx.conf: 512k masih
     * menampung payload JSON besar, 1m menampung seluruh gambar hasil kompresi
     * klien. Di atas 1m worst case memori (1,25 MB x worker_connections 1024
     * x worker_processes auto) tidak lagi sepadan.
     */
    public function test_client_body_buffer_size_dinyatakan_dan_wajar(): void
    {
        $this->assertSame(
            1,
            preg_match('/client_body_buffer_size\s+(\S+)\s*;/', $this->nginxConf, $m),
            'Direktif client_body_buffer_size tidak ditemukan (atau lebih dari satu) di docker/nginx.conf.'
        );

        $bytes = $this->toBytes($m[1]);
        $this->assertGreaterThanOrEqual(512 * 1024, $bytes, 'client_body_buffer_size < 512k: unggah foto 1 MB dan payload JSON besar kembali selalu di-spool ke disk.');
        $this->assertLessThanOrEqual(1024 * 1024, $bytes, 'client_body_buffer_size > 1m: worst case memori per worker (1,25 MB x 1024 koneksi) melebihi yang didokumentasikan.');
    }

    /**
     * Angka worst case memori harus ikut tertulis, bukan hanya ada di kepala.
     * Tanpa ini, orang berikutnya menaikkan buffer "sedikit" tanpa menghitung
     * konsekuensinya pada container ber-RAM kecil.
     */
    public function test_trade_off_memori_buffer_terdokumentasi_dengan_angka(): void
    {
        $komentar = $this->komentarSebelum('client_body_buffer_size');

        $this->assertStringContainsString('worker_connections', $komentar, 'Komentar buffer harus menyebut worker_connections agar perkalian worst case bisa ditelusuri.');
        $this->assertMatchesRegularExpression('/1024/', $komentar, 'Komentar buffer harus mencantumkan jumlah koneksi yang dipakai untuk menghitung worst case.');
        $this->assertMatchesRegularExpression('/\d([.,]\d+)?\s*(GB|GiB)/', $komentar, 'Komentar buffer harus menulis hasil perkalian worst case (GB), bukan hanya ukuran buffernya.');
    }

    /**
     * Plafon body 100M adalah baseline yang sengaja dipertahankan (RC-1 bukan soal
     * batas ukuran). Test ini bernilai karena /etc/nginx/nginx.conf Alpine menyetel
     * `client_max_body_size 1m;` di konteks http (aports main/nginx/nginx.conf:43):
     * kalau baris kita hilang, dokumen 50 MB ditolak 413 sebelum Laravel melihatnya.
     */
    public function test_client_max_body_size_tetap_100m(): void
    {
        $jumlah = preg_match_all('/client_max_body_size\s+(\S+)\s*;/', $this->nginxConf, $m);
        $this->assertSame(1, $jumlah, 'docker/nginx.conf harus memuat tepat satu client_max_body_size (bawaan Alpine 1m di http harus ditimpa di server).');

        $this->assertSame(100 * 1024 * 1024, $this->toBytes($m[1][0]), 'client_max_body_size bukan 100M: plafon sistem di atas batas aplikasi 50 MB hilang.');
    }

    /**
     * Setiap direktori spool yang dijanjikan nginx.conf — termasuk uwsgi dan scgi yang
     * tidak dipakai location mana pun — harus benar-benar dibuat saat build, beserta
     * induknya. nginx hanya membuat direktori TERDALAM: dengan induk hilang ia gagal
     * dengan "[emerg] mkdir() ... failed (2: No such file or directory)", dan dengan
     * induk yang tidak bisa ditulis uid lain gagal dengan "(13: Permission denied)".
     */
    public function test_semua_direktori_spool_dibuat_oleh_dockerfile(): void
    {
        $mkdir = array_merge([], ...array_map(
            fn (array $argv): array => $argv,
            $this->commandCalls($this->shell, 'mkdir')
        ));

        $this->assertNotEmpty($mkdir, 'Perintah mkdir tidak ditemukan di Dockerfile.');
        $this->assertContains('-p', $mkdir, 'mkdir harus memakai -p agar direktori induk ikut ada.');

        $target = array_values(array_filter($mkdir, fn (string $a): bool => ! str_starts_with($a, '-')));
        $this->assertContains(
            self::TEMP_DIR,
            $target,
            'Induk '.self::TEMP_DIR.' harus ikut dibuat: nginx hanya membuat leaf, dan mode bawaan aports (0700) membuat leaf tambahan tidak bisa dibuat saat runtime.'
        );

        foreach ($this->spoolPaths() as $directive => $entry) {
            $this->assertContains(
                $entry['path'],
                $target,
                "Dockerfile harus membuat {$entry['path']} (mkdir -p) sebelum nginx start, karena nginx men-create path ini saat start walau tidak dideklarasikan."
            );
        }
    }

    /**
     * Inti RC-1: direktori spool adalah milik user worker nginx (Alpine memakai
     * "user nginx;"), BUKAN www-data. `chown -R www-data:www-data /var/lib/nginx`
     * membuat worker tidak bisa menulis body -> HTTP 500 untuk semua POST besar.
     *
     * Yang dijaga di sini SIFATNYA, bukan sintaks shell: nama user worker dibaca dari
     * /etc/nginx/nginx.conf (sed atau awk sama-sama sah) dan build gagal bila nama itu
     * kosong atau usernya tidak ada.
     */
    public function test_direktori_spool_bukan_milik_www_data(): void
    {
        $spec = $this->chownSpecUntuk(self::NGINX_STATE_DIR);
        $this->assertNotSame('', $spec, 'Dockerfile tidak menetapkan pemilik '.self::NGINX_STATE_DIR.'.');
        $this->assertStringNotContainsString(
            'www-data:',
            $spec,
            'Direktori spool nginx di-chown ke '.$spec.': worker nginx tidak bisa menulis body -> HTTP 500 untuk semua POST besar.'
        );
        $this->assertStringContainsString(
            '$worker_user',
            $spec,
            'Pemilik '.self::NGINX_STATE_DIR.' harus berasal dari variabel worker_user, bukan nama user yang ditebak: '.$spec
        );

        $this->assertMatchesRegularExpression(
            '/worker_user="\$\((sed|awk).*?\/etc\/nginx\/nginx\.conf/s',
            $this->shell,
            'User worker harus dibaca dari /etc/nginx/nginx.conf (bukan hardcode) agar kepemilikan tidak bergeser diam-diam lagi.'
        );

        // Fail-fast: nama kosong atau user tidak ada membuat build merah, lebih murah
        // daripada container yang sunyi menolak upload.
        $this->assertMatchesRegularExpression('/\[\s*-n\s+"\$worker_user"\s*\]/', $this->shell, 'Gagal cepat bila "user" tidak terbaca dari /etc/nginx/nginx.conf hilang dari Dockerfile.');
        $this->assertMatchesRegularExpression('/id -u "\$worker_user"/', $this->shell, 'Gagal cepat bila user worker tidak ada di container hilang dari Dockerfile.');
    }

    /**
     * PENTING-1: `/var/lib/nginx` harus bisa DILINTASI dan `/var/lib/nginx/tmp` harus
     * bisa DITULIS oleh uid yang bukan pemiliknya. Mode bawaan aports adalah 0750 dan
     * 0700 milik nginx: bila container Coolify dijalankan sebagai uid non-root selain
     * nginx, direktif "user" diabaikan, leaf tambahan (uwsgi/scgi) tidak bisa dibuat,
     * dan nginx mati saat start dengan errno 13 pada mkdir — lihat docblock kelas.
     *
     * 1777 (sticky, seperti /tmp) dipilih, bukan 0777: uid lain boleh membuat entri
     * tetapi tidak boleh menghapus entri milik uid lain. Berkas spool sendiri 0600
     * milik worker, jadi isi upload tidak terbuka untuk uid lain.
     */
    public function test_induk_spool_terbuka_untuk_uid_non_pemilik(): void
    {
        $modeState = $this->chmodModeFor(self::NGINX_STATE_DIR);
        $this->assertNotSame(
            '',
            $modeState,
            self::NGINX_STATE_DIR.' tidak pernah di-chmod. Bawaan aports adalah 0750 nginx:nginx, sehingga uid lain tidak bisa melintasinya sama sekali: worker gagal menjangkau /var/lib/nginx/tmp/client_body dengan errno 13 pada open(), bukan pada mkdir.'
        );
        $this->assertTrue(
            $this->dapatDilintasiOthers($modeState),
            self::NGINX_STATE_DIR.' mendapat mode '.$modeState.': "others" tidak memiliki r-x, path di bawahnya tidak dapat dilintasi uid non-pemilik.'
        );

        $modeTmp = $this->chmodModeFor(self::TEMP_DIR);
        $this->assertNotSame(
            '',
            $modeTmp,
            self::TEMP_DIR.' tidak pernah di-chmod. Bawaan aports adalah 0700 nginx:nginx; nginx membuat leaf untuk SEMUA path hasil compile (termasuk uwsgi/scgi) dan tidak pernah membuka induknya -> [emerg] mkdir() ... failed (13) dan nginx gagal start.'
        );
        $this->assertTrue(
            $this->dapatDitulisOthers($modeTmp),
            self::TEMP_DIR.' mendapat mode '.$modeTmp.': uid non-pemilik tidak boleh membuat direktori anak di dalamnya (errno 13 saat start).'
        );
        $this->assertTrue(
            $this->sticky($modeTmp),
            self::TEMP_DIR.' mendapat mode '.$modeTmp.': tanpa sticky bit, uid lain dapat menghapus direktori spool milik worker.'
        );
    }

    /** Leaf spool juga harus world-writable untuk uid apa pun. */
    public function test_daun_spool_dapat_ditulis_oleh_uid_apa_pun(): void
    {
        $paths = $this->spoolPaths();
        $this->assertNotEmpty($paths, 'Tidak ada satu pun path spool di docker/nginx.conf, jadi loop di bawah tidak menguji apa-apa.');
        $this->assertCount(count(self::TEMP_DIRECTIVES), $paths, 'Jumlah path spool di docker/nginx.conf tidak sama dengan daftar '.implode(', ', self::TEMP_DIRECTIVES).'.');

        foreach ($paths as $directive => $entry) {
            $mode = $this->chmodModeFor($entry['path']);
            $this->assertNotSame('', $mode, "{$entry['path']} tidak pernah di-chmod oleh Dockerfile.");
            $this->assertTrue(
                $this->dapatDitulisOthers($mode),
                "{$entry['path']} mendapat mode {$mode}: uid non-pemilik tidak bisa menulis body spool (errno 13 -> HTTP 500)."
            );
            $this->assertTrue(
                $this->sticky($mode),
                "{$entry['path']} mendapat mode {$mode}: tanpa sticky bit, uid lain bisa menghapus berkas spool milik worker."
            );
        }
    }

    /** docker/nginx.conf harus tetap seimbang kurungnya (satu blok server utuh). */
    public function test_struktur_file_seimbang(): void
    {
        $this->assertSame(
            substr_count($this->nginxConf, '{'),
            substr_count($this->nginxConf, '}'),
            'Kurung kurawal docker/nginx.conf tidak seimbang.'
        );
    }

    /**
     * Perilaku parser, bukan hanya keberadaannya: sed di dalam Dockerfile dijalankan
     * sungguhan pada beberapa varian /etc/nginx/nginx.conf. Ini menutup satu-satunya
     * jalur RC-1 yang tidak bisa dieksekusi reviewer (parsing user worker) sejauh
     * host ini punya sed; yang tersisa hanyalah memastikan busybox (bukan GNU/BSD sed)
     * menyetujui polanya -- dan pola ini sengaja hanya memakai "*" pada character
     * class POSIX, tanpa interval expression.
     */
    public function test_parser_user_worker_mengambil_nilai_directive_user(): void
    {
        $sed = trim((string) @shell_exec('command -v sed'));

        if ($sed === '' || ! is_executable($sed)) {
            $this->markTestSkipped('Host ini tidak punya sed untuk menjalankan parser.');
        }

        $cocok = preg_match('/worker_user="\$\(sed -n \'([^\']*)\'[^)]*\/etc\/nginx\/nginx\.conf/', $this->shell, $m);

        $this->assertSame(1, $cocok, 'Parser user worker di Dockerfile tidak ditemukan dalam bentuk [sed -n <program> ... /etc/nginx/nginx.conf], jadi test ini tidak lagi menguji script yang benar-benar dipakai build.');

        $program = $m[1];
        $dir = sys_get_temp_dir().'/kormi-user-parser-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);

        try {
            foreach ($this->fixtureUserWorker() as $label => [$isi, $harapan]) {
                $berkas = $dir.'/nginx-'.md5($label).'.conf';
                file_put_contents($berkas, $isi);

                $process = new Process(
                    ['sh', '-c', 'worker_user="$(sed -n "$1" "$2" | head -n1)"; printf %s "$worker_user"', 'sh', $program, $berkas]
                );
                $process->run();

                $this->assertSame(0, $process->getExitCode(), "sed menolak program parser ($label): ".$process->getErrorOutput());
                $this->assertSame($harapan, $process->getOutput(), "Parser salah membaca user worker pada fixture '{$label}'.");
            }
        } finally {
            $this->bersihkan($dir);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private function fixtureUserWorker(): array
    {
        return [
            'bawaan Alpine' => ["user nginx;\n", 'nginx'],
            'spasi ganda' => ["user    nginx;\n", 'nginx'],
            'tab' => ["user\tnignx_tab;\n", 'nignx_tab'],
            'baris berkomentar diabaikan' => ["#user nobody;\nuser  nginx;\n", 'nginx'],
            'direktif berawalan user tidak ikut' => ["username palsu;\nuser nginx;\n", 'nginx'],
            'spasi sebelum titik-koma' => ["user nginx ;\n", 'nginx'],
        ];
    }

    /**
     * Validasi sungguhan dengan binary nginx, bukan hanya pencocokan teks: menangkap
     * direktif yang salah tulis (mis. uwsgi_temp_path pada build tanpa modul uwsgi),
     * deklarasi ganda, dan level yang bertabrakan. Di-*skip* bila nginx tidak terpasang
     * (CI gambar PHP tidak punya nginx) — karena itu test tekstual di atas tetap wajib.
     *
     * Path /var/lib/nginx dan /var/www tidak ada di host uji, jadi config dirender ke
     * direktori sementara: ini menguji SINTAKS + perilaku pembuatan direktori, bukan
     * kepemilikan file di dalam image.
     */
    public function test_config_diterima_nginx_bila_binary_tersedia(): void
    {
        $binary = trim((string) @shell_exec('command -v nginx'));

        if ($binary === '' || ! is_executable($binary)) {
            $this->markTestSkipped('Binary nginx tidak tersedia di host ini; validasi sintaks dilakukan saat build image.');
        }

        $sandbox = sys_get_temp_dir().'/kormi-nginx-test-'.bin2hex(random_bytes(4));
        $rendered = str_replace(
            [self::NGINX_STATE_DIR.'/tmp', '/var/www/html/public', 'include fastcgi_params;'],
            [$sandbox.'/libtmp', $sandbox.'/htdocs', '# fastcgi_params diabaikan di sandbox'],
            $this->nginxRaw
        );

        mkdir($sandbox.'/libtmp', 0755, true);
        mkdir($sandbox.'/htdocs', 0755, true);
        file_put_contents($sandbox.'/default.conf', $rendered);
        file_put_contents($sandbox.'/main.conf', "pid {$sandbox}/nginx.pid;\nerror_log {$sandbox}/error.log warn;\nevents { worker_connections 1024; }\nhttp {\n    include {$sandbox}/default.conf;\n}\n");

        try {
            $process = new Process([$binary, '-t', '-c', $sandbox.'/main.conf', '-p', $sandbox]);
            $process->run();

            $this->assertSame(0, $process->getExitCode(), "nginx -t menolak docker/nginx.conf:\n".$process->getErrorOutput());
            $this->assertFileExists($sandbox.'/libtmp/client_body', 'nginx seharusnya membuat leaf client_body dari path yang dinyatakan.');
        } finally {
            $this->bersihkan($sandbox);
        }
    }

    /**
     * Ambil setiap deklarasi *_temp_path menjadi [directive => [path, levels]].
     * Sintaks nginx: <direktif> <path> [level1 [level2 [level3]]];
     *
     * @return array<string, array{path: string, levels: array<int, string>}>
     */
    private function spoolPaths(): array
    {
        $pattern = '/^\s*('.implode('|', self::TEMP_DIRECTIVES).')_temp_path\s+(\S+)((?:\s+\d+)*)\s*;/mi';
        preg_match_all($pattern, $this->nginxConf, $matches, PREG_SET_ORDER);

        $paths = [];
        foreach ($matches as $m) {
            $levels = array_values(array_filter(
                preg_split('/\s+/', trim($m[3])) ?: [],
                fn ($v) => $v !== ''
            ));
            $paths[$m[1]] = ['path' => $m[2], 'levels' => $levels];
        }

        return $paths;
    }

    /**
     * Isi Dockerfile sebagai satu teks shell: barungan bersambung digabung dan
     * komentar dibuang, sehingga tiap perintah RUN mudah dicocokkan.
     */
    private function joinedShell(string $dockerfile): string
    {
        $joined = preg_replace('/\\\\\s*\R\s*/', ' ', $dockerfile);

        return preg_replace('/^\s*#.*$/m', '', $joined) ?? '';
    }

    /**
     * Tiap pemanggilan perintah shell sebagai daftar argumen. Pemisah perintah (";" dan
     * "&") hanya dihitung di luar tanda kutip, karena sed/awk membawa ";" di dalam
     * script-nya sendiri (mis. kelas [^;[:space:]]).
     *
     * @return array<int, array<int, string>>
     */
    private function commandCalls(string $shell, string $command): array
    {
        preg_match_all('/(?<![\w-])'.preg_quote($command, '/').'\b((?:(?!;|&)[^\r\n])*|(?:"[^"]*"|\'[^\']*\')*)/', $shell, $matches);

        $calls = [];
        foreach ($matches[0] as $line) {
            $line = substr($line, strlen($command));
            // Potong pada pemisah perintah yang tidak berada di dalam kutip.
            $terbuka = null;
            $batas = strlen($line);
            for ($i = 0; $i < $batas; $i++) {
                $ch = $line[$i];
                if ($terbuka !== null) {
                    if ($ch === $terbuka) {
                        $terbuka = null;
                    }

                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $terbuka = $ch;

                    continue;
                }
                if ($ch === ';' || $ch === '&') {
                    $batas = $i;

                    break;
                }
            }

            $argv = array_values(array_filter(
                preg_split('/\s+/', trim(substr($line, 0, $batas))) ?: [],
                fn ($v) => $v !== ''
            ));

            if ($argv !== []) {
                $calls[] = $argv;
            }
        }

        return $calls;
    }

    /**
     * owner[:group] yang di-chown pada sebuah path (perintah terakhir yang menyebutnya).
     */
    private function chownSpecUntuk(string $path): string
    {
        $spec = '';

        foreach ($this->commandCalls($this->shell, 'chown') as $argv) {
            $args = array_values(array_filter($argv, fn (string $a): bool => ! str_starts_with($a, '-')));
            $targets = array_slice($args, 1);

            foreach ($targets as $target) {
                if (trim($target, '"\'') === $path) {
                    $spec = $args[0] ?? '';
                }
            }
        }

        return trim($spec, '"\'');
    }

    /**
     * Mode oktal terakhir yang diterapkan Dockerfile pada sebuah path, atau '' bila
     * path itu tidak pernah di-chmod.
     */
    private function chmodModeFor(string $path): string
    {
        $mode = '';

        foreach ($this->commandCalls($this->shell, 'chmod') as $argv) {
            $paths = array_slice(array_filter($argv, fn ($a) => ! str_starts_with($a, '-')), 1);
            foreach ($paths as $arg) {
                if (trim($arg, '"\'') === $path) {
                    $mode = $argv[0];
                }
            }
        }

        return trim($mode, '"\'');
    }

    /** Bit "others" boleh menulis (0o2 atau 0o3 atau 0o6/0o7 pada digit terakhir). */
    private function dapatDitulisOthers(string $mode): bool
    {
        if (! preg_match('/^[0-7]{3,4}$/', $mode)) {
            return false;
        }

        return ((int) substr($mode, -1) & 0o2) === 0o2;
    }

    /** Bit "others" boleh membaca + melintasi direktori (minimal 0o5). */
    private function dapatDilintasiOthers(string $mode): bool
    {
        if (! preg_match('/^[0-7]{3,4}$/', $mode)) {
            return false;
        }

        return ((int) substr($mode, -1) & 0o5) === 0o5;
    }

    /** Sticky bit (digit pertama dari mode 4 angka). */
    private function sticky(string $mode): bool
    {
        return strlen($mode) === 4 && ((int) $mode[0] & 0o1) === 0o1;
    }

    /**
     * Blok komentar yang tepat mendahului sebuah direktif, untuk menguji teks
     * penjelasan tanpa membaca komentar file lain.
     */
    private function komentarSebelum(string $direktif): string
    {
        $baris = preg_split('/\R/', $this->nginxRaw) ?: [];
        $indeks = null;
        foreach ($baris as $i => $teks) {
            if (! str_contains($teks, $direktif) || str_contains($teks, '#')) {
                continue;
            }
            $indeks = $i;

            break;
        }

        $this->assertNotNull($indeks, "Direktif {$direktif} tidak ditemukan di docker/nginx.conf.");

        $komentar = [];
        for ($i = $indeks - 1; $i >= 0; $i--) {
            $teks = trim($baris[$i]);
            if (! str_starts_with($teks, '#')) {
                if ($teks === '') {
                    continue;
                }

                break;
            }
            $komentar[] = ltrim($teks, '# ');
        }

        return implode("\n", array_reverse($komentar));
    }

    private function bersihkan(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $item = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($item as $entri) {
            $entri->isDir() ? @rmdir($entri->getPathname()) : @unlink($entri->getPathname());
        }

        @rmdir($dir);
    }

    private function toBytes(string $value): int
    {
        $value = strtolower(trim($value));
        $multiplier = match (true) {
            str_ends_with($value, 'g') => 1024 ** 3,
            str_ends_with($value, 'm') => 1024 ** 2,
            str_ends_with($value, 'k') => 1024,
            default => 1,
        };

        return ((int) (float) rtrim($value, 'gmk')) * $multiplier;
    }
}
