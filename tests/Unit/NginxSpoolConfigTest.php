<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Garda regresi RC-1 (upload >±10 KB -> HTTP 500 di Docker/Coolify).
 *
 * Body request yang melebihi client_body_buffer_size di-spool oleh worker nginx
 * ke client_body_temp_path. Bila direktori itu tidak bisa ditulis worker, nginx
 * membalas HTTP 500 (halaman bawaannya sendiri) sebelum Laravel melihat request,
 * sehingga upload di panel admin maupun halaman publik tampak "macet" tanpa pesan.
 *
 * Test ini membaca file konfigurasi apa adanya (tanpa booting app atau DB) karena
 * kegagalan RC-1 terjadi di lapisan nginx/Docker, bukan di kode PHP: kalau salah
 * satu direktif/kepemilikan di bawah ini hilang, gejala 500 itu kembali diam-diam.
 */
class NginxSpoolConfigTest extends TestCase
{
    /** Direktif temp yang relevan untuk arsitektur nginx -> php-fpm. */
    private const TEMP_DIRECTIVES = ['client_body', 'fastcgi', 'proxy', 'uwsgi', 'scgi'];

    /** Isi asli docker/nginx.conf, dipakai untuk memeriksa teks penjelasan. */
    private string $nginxRaw;

    /** docker/nginx.conf tanpa baris komentar, supaya pencocokan direktif tidak terbaca dari teks penjelasan. */
    private string $nginxConf;

    private string $dockerfile;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);

        $this->nginxRaw = file_get_contents($root.'/docker/nginx.conf');
        $this->nginxConf = preg_replace('/[ \t]*#[^\r\n]*/m', '', $this->nginxRaw) ?? '';
        $this->dockerfile = file_get_contents($root.'/Dockerfile');
    }

    /**
     * Direktori spool harus dinyatakan eksplisit (bukan hanya default hasil compile
     * paket) dan berada di konteks http. Dockerfile memasang file ini ke
     * /etc/nginx/http.d/default.conf yang di-include Alpine di DALAM blok http {},
     * jadi "konteks http" berarti barisnya muncul sebelum blok server { pertama.
     */
    public function test_direktori_spool_dinyatakan_di_konteks_http(): void
    {
        $serverPos = strpos($this->nginxConf, 'server {');
        $this->assertIsInt($serverPos, 'Blok server {} tidak ditemukan di docker/nginx.conf.');

        $paths = $this->spoolPaths();

        foreach (['client_body', 'fastcgi', 'proxy'] as $directive) {
            $this->assertArrayHasKey(
                $directive,
                $paths,
                "Direktif {$directive}_temp_path hilang dari docker/nginx.conf."
            );

            $position = strpos($this->nginxConf, $directive.'_temp_path');
            $this->assertLessThan(
                $serverPos,
                $position,
                "{$directive}_temp_path harus berada di konteks http (sebelum server {})."
            );
            $this->assertStringStartsWith(
                '/var/lib/nginx/',
                $paths[$directive]['path'],
                "Path {$directive}_temp_path harus berada di bawah /var/lib/nginx agar cocok dengan user worker nginx Alpine."
            );
        }
    }

    /**
     * Satu nama direktori tidak boleh dideklarasikan dua kali, apalagi dengan level
     * berbeda: nginx menolak start dengan
     * "[emerg] the same path name ... has the different levels than ...".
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
     * foto <= 1 MB hasil kompresi klien) supaya tidak selalu menyentuh disk,
     * tapi tetap masuk akal secara memori per koneksi aktif.
     */
    public function test_client_body_buffer_size_dinyatakan_dan_wajar(): void
    {
        $this->assertMatchesRegularExpression('/client_body_buffer_size\s+\S+\s*;/', $this->nginxConf);

        preg_match('/client_body_buffer_size\s+(\S+)\s*;/', $this->nginxConf, $m);

        $bytes = $this->toBytes($m[1]);
        $this->assertGreaterThanOrEqual(256 * 1024, $bytes, 'client_body_buffer_size terlalu kecil: POST besar kembali di-spool.');
        $this->assertLessThanOrEqual(8 * 1024 * 1024, $bytes, 'client_body_buffer_size terlalu besar: risiko pemakaian memori per koneksi.');
    }

    /** Plafon body 100M adalah baseline yang sengaja dipertahankan (RC-1 bukan soal batas ukuran). */
    public function test_client_max_body_size_tetap_100m(): void
    {
        preg_match('/client_max_body_size\s+(\S+)\s*;/', $this->nginxConf, $m);

        $this->assertSame(100 * 1024 * 1024, $this->toBytes($m[1]));
    }

    /**
     * Setiap direktori spool yang dijanjikan nginx.conf harus benar-benar dibuat
     * saat build. nginx hanya membuat direktori terdalam (ngx_create_dir), jadi
     * direktori induk yang hilang membuat nginx gagal start dengan
     * "[emerg] mkdir() ... failed (2: No such file or directory)" -- terverifikasi
     * lewat nginx -t.
     */
    public function test_semua_direktori_spool_dibuat_oleh_dockerfile(): void
    {
        $shell = $this->joinedShell();
        $mkdir = implode(' | ', $this->shellCommands($shell, 'mkdir'));

        $this->assertNotEmpty($mkdir, 'RUN mkdir tidak ditemukan di Dockerfile.');
        $this->assertMatchesRegularExpression('/\bmkdir\s+-p\b/', $mkdir);

        foreach ($this->spoolPaths() as $directive => $entry) {
            $this->assertStringContainsString(
                $entry['path'],
                $mkdir,
                "Dockerfile harus membuat {$entry['path']} (mkdir -p) sebelum nginx start."
            );
        }
    }

    /**
     * Inti RC-1: direktori spool adalah milik user worker nginx (Alpine memakai
     * "user nginx;"), BUKAN www-data. `chown -R www-data:www-data /var/lib/nginx`
     * membuat worker tidak bisa menulis body -> HTTP 500 untuk semua POST besar.
     */
    public function test_direktori_spool_bukan_milik_www_data(): void
    {
        $shell = $this->joinedShell();

        foreach ($this->shellCommands($shell, 'chown') as $command) {
            if (str_contains($command, 'www-data:www-data')) {
                $this->assertStringNotContainsString(
                    '/var/lib/nginx',
                    $command,
                    'Direktori spool nginx tidak boleh di-chown ke www-data: '.$command
                );
            }
        }

        // User worker dibaca dari config bawaan, bukan hardcode, agar kepemilikan
        // tidak bisa bergeser diam-diam; build gagal kalau usernya tidak ada.
        $this->assertMatchesRegularExpression('/worker_user="\$\(awk.*\/etc\/nginx\/nginx\.conf/', $shell);
        $this->assertMatchesRegularExpression('/id -u "\$worker_user"/', $shell);
        $this->assertMatchesRegularExpression('/chown -R "\$worker_user":www-data \/var\/lib\/nginx/', $shell);
    }

    /**
     * Mode direktori spool harus bisa ditulis oleh UID apa pun yang akhirnya
     * menjalankan worker. Bila master nginx tidak root, direktif "user" diabaikan
     * dan nginx tidak mem-chown direktori temp, jadi 1777 (sticky, seperti /tmp)
     * adalah jaring pengaman untuk container non-root di Coolify.
     */
    public function test_direktori_spool_dapat_ditulis_oleh_uid_apa_pun(): void
    {
        $shell = $this->joinedShell();

        $chmods = $this->shellCommands($shell, 'chmod');
        $worldWritable = array_values(array_filter(
            $chmods,
            fn (string $c): bool => (bool) preg_match('/\bchmod\s+(1777|-R\s+1777|777)\b/', $c)
        ));
        $this->assertNotEmpty($worldWritable, 'Direktori spool tidak lagi dibuat writable untuk semua uid.');

        foreach ($this->spoolPaths() as $directive => $entry) {
            $covered = array_filter(
                $worldWritable,
                fn (string $c): bool => str_contains($c, $entry['path'])
            );
            $this->assertNotEmpty($covered, "{$entry['path']} tidak mendapat mode sticky/world-writable.");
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
    private function joinedShell(): string
    {
        $joined = preg_replace('/\\\\\s*\R\s*/', ' ', $this->dockerfile);

        return preg_replace('/^\s*#.*$/m', '', $joined) ?? '';
    }

    /**
     * Ambil tiap pemanggilan perintah shell beserta argumennya. Argument berhenti
     * pada ";" atau "&" (pemisah perintah), termasuk saat titik-titik berada di
     * dalam tanda kutip seperti program awk.
     *
     * @return array<int, string>
     */
    private function shellCommands(string $shell, string $command): array
    {
        preg_match_all('/(?<![\w-])'.preg_quote($command, '/').'\b([^;&]*)/', $shell, $matches);

        return array_map('trim', $matches[0]);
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
