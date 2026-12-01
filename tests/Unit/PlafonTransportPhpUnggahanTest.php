<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Garda regresi plafon transport PHP untuk unggahan (RC-3 dan koreksi RC-9).
 *
 * Rantai plafon yang harus tetap utuh, dari dalam ke luar:
 *
 *   aturan menu 50 MB -> staging Livewire max:51200 -> upload_max_filesize 60M
 *     -> post_max_size 64M -> client_max_body_size 100M
 *
 * Angka-angka itu hidup di LIMA tempat berbeda (public/.user.ini, app/**, routes/**,
 * config/livewire.php, docker/nginx.conf) dan tidak ada satu pun yang dibaca dari
 * yang lain, jadi mereka bisa bergeser sendiri. Itu sudah terjadi dua kali:
 *
 * 1. Dockerfile menulis upload_max_filesize/post_max_size = 100M sementara
 *    public/.user.ini menahan 12M/13M. Keduanya PHP_INI_PER_DIR, jadi nilai
 *    per-direktori yang menang: body 13.700.000 byte dibuang
 *    Illuminate\Http\Middleware\ValidatePostSize (HTTP 413) padahal aturan menu
 *    memvalidasi 50 MB.
 * 2. Setelah plafon naik, produksi 2026-12-02 menunjukkan ambang berpindah ke
 *    64 x 1048576 = 67.108.864 byte (multipart 50 MiB -> 419, 105 MB -> 413 dari
 *    nginx). Rantainya benar; yang masih perlu dijaga adalah display_errors,
 *    karena body urlencoded/JSON di-parse PHP di dalam memori dan fatal akibatnya
 *    sempat dikirim ke klien sebagai HTTP 200 sebelum ValidatePostSize menjawab.
 *
 * Test ini tanpa DB dan tanpa binary: ia membaca file sumber apa adanya dan
 * meniru cara tests/Unit/NginxSpoolConfigTest.php menjaga sisi nginx. Angka tidak
 * di-hardcode dari file ke file — setiap batas diambil dari sumbernya saat test
 * berjalan, supaya kenaikan aturan menu menagih .user.ini, bukan pengguna di
 * /admin/undangan yang menemukannya lebih dulu.
 */
class PlafonTransportPhpUnggahanTest extends TestCase
{
    private const USER_INI = 'public/.user.ini';

    private const NGINX_CONF = 'docker/nginx.conf';

    private const DOCKERFILE = 'Dockerfile';

    private const LIVEWIRE_CONFIG = 'config/livewire.php';

    /**
     * Akar yang dipindai untuk aturan max:. routes/ ikut karena ada validasi
     * inline di sana (routes/backend.php), bukan hanya di app/Livewire/**.
     */
    private const ARAH_SUMBER = ['app', 'routes'];

    /** Direktif yang wajib ada; hilangnya satu menjatuhkan nilai ke bawaan php.ini. */
    private const KUNCI_WAJIB = [
        'upload_max_filesize',
        'post_max_size',
        'memory_limit',
        'max_execution_time',
        'max_input_time',
        'display_errors',
        'log_errors',
    ];

    /**
     * Penanda bahwa sebuah `max:N` adalah aturan UKURAN BERKAS (satuan KB), bukan
     * panjang teks. Aturan ukuran selalu berdampingan dengan file/image/mimes; tanpa
     * penanda ini `'nama' => 'max:150'` akan ikut dibaca sebagai plafon 150 KB.
     */
    private const PENANDA_UKUAN_BERKAS = ['file', 'image', 'mimes', 'mimeTypes', 'uploaded'];

    /** Klaim plafon staging lama yang tidak boleh tersisa di komentar .user.ini. */
    private const KLAIM_KEDALUWARSA = ['12 MB', '12MB', 'max:12288'];

    /**
     * Fakta yang harus tetap tertulis di komentar: kalau salah satu hilang, artinya
     * ada orang yang menyederhanakan diagnosis yang sudah terukur.
     */
    private const KEWAJIBAN_KOMENTAR = [
        'client_max_body_size',
        'config/livewire.php',
        'waktu CPU',
        'fastcgi_read_timeout',
        'urlencoded',
        'multi-berkas',
        'display_errors',
        'request-startup',
        'memory_limit/4',
        'HTTP 502',
    ];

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
            self::USER_INI.' hilang. File ini justru yang menentukan plafon PHP di container (PHP_INI_PER_DIR menimpa conf.d yang ditulis Dockerfile). Herd dan `php artisan serve` memang tidak membacanya — lihat komentar file sebelum mempertimbangkan menghapusnya.'
        );

        $this->userIniRaw = (string) file_get_contents($this->path(self::USER_INI));
        // Komentar PHP_INI dimulai ";" (tanda "#" juga diterima), keduanya dibuang untuk pencocokan direktif.
        $this->userIniKonf = (string) preg_replace('/^[ \t]*[;#][^\r\n]*\R/m', '', $this->userIniRaw);
        $this->nginxKonf = (string) preg_replace('/[ \t]*#[^\r\n]*/m', '', (string) file_get_contents($this->path(self::NGINX_CONF)));
        $this->dockerfile = (string) file_get_contents($this->path(self::DOCKERFILE));
        $this->livewireConfig = (string) file_get_contents($this->path(self::LIVEWIRE_CONFIG));
    }

    /**
     * (PENTING-6) Direktif yang ditulis dua kali tidak menghasilkan error: PHP memakai
     * nilai TERAKHIR dan baris pertamanya jadi sunyi. Reviewer membuktikan bahwa
     * pencocokan "kecocokan pertama" membuat duplikat upload_max_filesize = 12M di
     * akhir file LULUS di semua assertion. Jadi setiap kunci wajib muncul tepat sekali.
     */
    public function test_setiap_direktif_hanya_dinyatakan_sekali(): void
    {
        $this->assertMatchesRegularExpression(
            '/^[a-z_]+\s*=/m',
            $this->userIniKonf,
            self::USER_INI.' tidak memuat satu direktif pun yang terbaca setelah komentarnya dibuang.'
        );

        $jumlah = [];

        if (preg_match_all('/^\s*([a-zA-Z_][a-zA-Z0-9_.]*)\s*=/m', $this->userIniKonf, $cocok)) {
            foreach ($cocok[1] as $kunci) {
                $jumlah[$kunci] = ($jumlah[$kunci] ?? 0) + 1;
            }
        }

        $this->assertNotEmpty($jumlah, 'Tidak ada direktif yang bisa didaftar dari '.self::USER_INI.'.');

        foreach ($jumlah as $kunci => $n) {
            $this->assertSame(1, $n, sprintf(
                'Direktif "%s" dinyatakan %d kali di %s. PHP memakai nilai TERAKHIR, jadi kemunculan sebelumnya sunyi dan test yang membaca kecocokan pertama akan lulus padahal nilai aktifnya berbeda. Nyatakan setiap kunci sekali saja.',
                $kunci,
                $n,
                self::USER_INI
            ));
        }
    }

    /**
     * Semantik "nilai terakhir menang" diuji dengan teks, bukan dengan mutasi file,
     * supaya helper yang meniru PHP ikut terjaga.
     */
    public function test_nilai_direktif_terakhir_menang_sesuai_semantik_php(): void
    {
        $contoh = "upload_max_filesize = 60M\npost_max_size = 64M\nupload_max_filesize = 12M\n";

        $this->assertSame(
            ['60M', '12M'],
            $this->kemunculanDirektifDari($contoh, 'upload_max_filesize'),
            'Helper harus melihat SEMUA kemunculan, bukan berhenti di yang pertama.'
        );

        $this->assertSame(
            '12M',
            $this->nilaiDirektifDari($contoh, 'upload_max_filesize'),
            'PHP memakai nilai terakhir; helper yang mengambil nilai pertama memberi angka yang tidak berlaku di runtime.'
        );

        $this->assertSame('', $this->nilaiDirektifDari($contoh, 'max_input_time'), 'Kunci yang tidak ada harus menghasilkan string kosong, bukan nol atau false.');
    }

    /**
     * Setiap kunci transport harus benar-benar dinyatakan. Kalau salah satu hilang,
     * nilainya jatuh ke bawaan php.ini pada image resmi (2M/8M) dan unggahan besar
     * kembali ditolak tanpa satu pun pesan dari aplikasi.
     */
    public function test_user_ini_memuat_seluruh_kunci_transport(): void
    {
        foreach (self::KUNCI_WAJIB as $kunci) {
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
     * (MINOR-1) Test ini HANYA menguji konversi satuan. Angka file tidak dipin di sini,
     * supaya plafon yang sah tetapi berbeda (misalnya post_max_size = 65M) tidak gagal
     * di test aritmetika. Ambang 13M adalah angka yang terukur di produksi, jadi ia
     * dipakai sebagai bukti model satuannya benar.
     */
    public function test_matematika_satuan_sesuai_perilaku_php(): void
    {
        $this->assertSame(67108864, $this->toBytes('64M'), '64M harus 64 x 1048576 byte.');
        $this->assertSame(62914560, $this->toBytes('60M'), '60M harus 60 x 1048576 byte.');
        $this->assertSame(1048576, $this->toBytes('1M'), '1M harus 1048576 byte, bukan 1000000.');
        $this->assertSame(68157440, $this->toBytes('65M'), '65M harus 65 x 1048576 byte.');
        $this->assertSame(1024, $this->toBytes('1K'), '1K harus 1024 byte.');
        $this->assertSame(1073741824, $this->toBytes('1G'), '1G harus 1024 x 1024 x 1024 byte.');
        $this->assertSame(52428800, 51200 * 1024, 'max:51200 (KB) harus 52.428.800 byte.');

        // Ambang yang benar-benar terukur di produksi waktu post_max_size masih 13M:
        // 13.600.000 B lolos (419), 13.700.000 B ditolak (413).
        $ambangLama = $this->toBytes('13M');
        $this->assertSame(13631488, $ambangLama);
        $this->assertGreaterThan(13600000, $ambangLama, 'Model satuan tidak cocok dengan ambang terukur 13.600.000 B yang lolos.');
        $this->assertLessThan(13700000, $ambangLama, 'Model satuan tidak cocok dengan ambang terukur 13.700.000 B yang ditolak.');
    }

    /**
     * (MINOR-1) Pin angka dipindah ke test sendiri dengan pesan yang menyebut file
     * sumber: berkas 50 MiB harus muat di upload_max_filesize dan body-nya harus muat
     * di post_max_size, TANPA memaksa nilainya persis 60M/64M.
     */
    public function test_plafon_file_memberi_ruang_di_atas_aturan_menu_50_mebibyte(): void
    {
        $limaPuluhMebibyte = 51200 * 1024;
        $upload = $this->toBytes($this->userIni('upload_max_filesize'));
        $post = $this->toBytes($this->userIni('post_max_size'));

        $this->assertGreaterThanOrEqual(
            $limaPuluhMebibyte,
            $upload,
            sprintf(
                '%s: upload_max_filesize = %s (%d B) tidak menutupi berkas 50 MiB (%d B) yang diizinkan app/Livewire/Backend/Unduhan/UnduhanKelola.php dan app/Livewire/Backend/Kormi/Event/EventKelola.php. PHP menolak berkas yang lebih besar dari nilai ini sebelum komponen sempat memvalidasi.',
                self::USER_INI,
                $this->userIni('upload_max_filesize'),
                $upload,
                $limaPuluhMebibyte
            )
        );

        $this->assertGreaterThan($limaPuluhMebibyte, $post, sprintf('%s: post_max_size = %s (%d B) harus di atas berkas 50 MiB, bukan hanya di atas upload_max_filesize.', self::USER_INI, $this->userIni('post_max_size'), $post));
        $this->assertLessThanOrEqual($this->toBytes('100M'), $post, 'post_max_size tidak boleh melewati 100M: di atas itu client_max_body_size docker/nginx.conf yang menjawab, dan Livewire tidak membacanya.');
    }

    /**
     * (i) Plafon PHP harus menutupi aturan ukuran berkas TERBESAR di aplikasi.
     * Angkanya hasil scan, bukan "50" yang di-hardcode: kalau besok ada menu yang
     * mengizinkan 80 MB, guard inilah yang menagih .user.ini.
     */
    public function test_upload_max_filesize_menutup_aturan_ukuran_terbesar_di_app(): void
    {
        $pindaian = $this->aturanUkuranBerkasTerbesar();
        $terbesar = $pindaian['terbesar'];

        $this->assertGreaterThan(
            0,
            $terbesar['kb'],
            'Scanner tidak menemukan aturan max: ukuran berkas apa pun di '.implode('/', self::ARAH_SUMBER).'. Assertion tanpa hasil bukan kelulusan — periksa penanda '.implode('/', self::PENANDA_UKUAN_BERKAS).'.'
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
     * (MINOR-4 + MINOR-5) Logika pemindai diuji langsung dengan potongan kode, supaya
     * aturan teks panjang tidak lagi tersalah baca jadi plafon berkas dan array
     * multi-baris tidak lolos senyap.
     */
    public function test_scanner_membedakan_aturan_berkas_dari_aturan_teks(): void
    {
        // Nilai 'kunci' => '...': hanya teks pada string itu sendiri yang dinilai.
        $teks = "<?php\nreturn ['catatan' => 'nullable|string|max:99999', 'body' => 'string|max:65535'];\n";
        $this->assertSame([], $this->aturanUkuranBerkas($teks, 'fixture-teks.php')['tercatat'], 'Aturan panjang teks tidak boleh dihitung sebagai plafon berkas.');

        // Elemen array aturan (pola app/Livewire/Mobile/Angket.php: aturanFotoBukti).
        $list = "<?php\nreturn ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:10240'];\n";
        $hasil = $this->aturanUkuranBerkas($list, 'fixture-list.php');
        $this->assertSame([10240], array_column($hasil['tercatat'], 'kb'), 'Array aturan multi-baris/multi-elemen harus tetap terbaca sebagai aturan berkas.');

        // Konkatenasi dengan variabel: nilainya tidak bisa dipastikan, jadi dilewati.
        $sambung = "<?php\n\$request->validate(['foto' => 'required|image|mimes:' . \$raster . '|max:99999']);\n";
        $hasilSambung = $this->aturanUkuranBerkas($sambung, 'fixture-sambung.php');
        $this->assertSame([], $hasilSambung['tercatat'], 'Aturan hasil konkatenasi tidak boleh dihitung sebagai plafon.');
        $this->assertSame(['konkatenasi'], array_column($hasilSambung['dilewati'], 'alasan'), 'Konkatenasi harus tercatat sebagai dilewati, bukan hilang tanpa jejak.');

        // Nilai langsung dengan penanda file: dihitung.
        $berkas = "<?php\n\$rules['uploadBerkas'] = 'nullable|file|mimes:pdf|max:51200';\n";
        $this->assertSame([51200], array_column($this->aturanUkuranBerkas($berkas, 'fixture-berkas.php')['tercatat'], 'kb'));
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

        $this->assertGreaterThan(0, $staging['kb'], 'max: pada temporary_file_upload.rules tidak terbaca dari '.self::LIVEWIRE_CONFIG.'. Periksa pola pemenggalan blok rules (array multi-baris sah, komentar sebaris harus diabaikan).');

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
     * (MINOR-2) max_input_time sah bernilai -1 (bawaan PHP: ikut max_execution_time)
     * atau 0 (tanpa batas). Keduanya bukan kesalahan konfigurasi, jadi tidak boleh
     * dianggap tabrakan oleh test mana pun.
     */
    public function test_batas_waktu_menerima_nilai_khusus_php(): void
    {
        $input = (int) $this->userIni('max_input_time');
        $eksekusi = (int) $this->userIni('max_execution_time');

        $this->assertGreaterThanOrEqual(-1, $input, 'max_input_time = '.$this->userIni('max_input_time').' bukan nilai sah (yang sah: -1, 0, atau jumlah detik).');
        $this->assertGreaterThanOrEqual(-1, $eksekusi, 'max_execution_time = '.$this->userIni('max_execution_time').' bukan nilai sah.');

        if ($input > 0 && $eksekusi > 0) {
            $this->assertGreaterThanOrEqual($eksekusi, $input, 'max_input_time sebaiknya tidak lebih kecil dari max_execution_time: fase parsing input dihitung dalam umur request.');
        }
    }

    /**
     * Fatal PHP yang dirender ke klien adalah kebocoran (memory_limit + path absolut)
     * dan statusnya HTTP 200, jadi ia harus ditutup di sini. log_errors = 1 memastikan
     * pesannya tetap terbaca; error_log tidak diset sehingga FPM mengirimnya ke stderr
     * dan masuk `docker logs`.
     */
    public function test_display_errors_ditutup_dan_log_errors_dinyalakan(): void
    {
        $this->assertSame(
            '0',
            $this->userIni('display_errors'),
            'display_errors harus 0 di '.self::USER_INI.': body urlencoded yang melewati post_max_size menghabisi memory_limit dan fatal-nya dikirim ke klien sebagai HTTP 200 (terukur di produksi: 67.200.000 B -> "Allowed memory size of 268435456 bytes exhausted", 153 B, tanpa header Laravel).'
        );

        $this->assertSame(
            '1',
            $this->userIni('log_errors'),
            'log_errors = 1 wajib menyertai display_errors = 0; kalau keduanya mati, kegagalan transport hanya terlihat sebagai respons kosong.'
        );

        $this->assertSame(
            '',
            $this->userIni('error_log'),
            'error_log sengaja tidak diset di sini: bawaan FPM menulis ke stderr sehingga pesan tetap muncul di log container, dan mengarahkannya ke berkas bisa bertabrakan dengan mount volume.'
        );
    }

    /**
     * public/.user.ini adalah plafon PHP yang benar-benar berlaku di container, jadi
     * isinya harus menjelaskan rantai yang benar — bukan lagi plafon staging lama.
     */
    public function test_komentar_user_ini_tidak_mengklaim_angka_kedaluwarsa(): void
    {
        $komentar = $this->komentarUserIni();

        $this->assertNotSame('', $komentar, self::USER_INI.' kehilangan blok komentar penjelas sama sekali.');

        foreach (self::KLAIM_KEDALUWARSA as $klaim) {
            $this->assertStringNotContainsString($klaim, $komentar, "Komentar masih menyebut \"{$klaim}\" — plafon staging tidak lagi sebesar itu, dan angka inilah yang membuat orang salah mendiagnosis 413.");
        }

        foreach (self::KEWAJIBAN_KOMENTAR as $fakta) {
            $this->assertStringContainsString($fakta, $komentar, "Komentar tidak lagi menyebut \"{$fakta}\". Fakta itu hasil ukur, bukan hiasan: tanpa dia, orang mengira batasnya ada di tempat lain.");
        }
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

        // Dockerfile tidak menyentuh display_errors/log_errors: kalau nanti diset di
        // sana, nilai per-direktori ini yang menang dan keputusannya harus disamakan.
        foreach (['display_errors', 'log_errors'] as $kunci) {
            $this->assertArrayNotHasKey($kunci, $dockerfile, sprintf(
                'Dockerfile kini menyetel %s = %s sementara public/.user.ini menyetelnya sendiri. .user.ini yang berlaku di FPM; samakan keduanya agar tidak ada dua sumber kebenaran.',
                $kunci,
                $dockerfile[$kunci] ?? '(tidak diset)'
            ));
        }
    }

    // ----------------------------------------------------------------------------------
    // Helper
    // ----------------------------------------------------------------------------------

    private function path(string $relative): string
    {
        return $this->root.'/'.$relative;
    }

    /**
     * Semua kemunculan "kunci = nilai" pada teks INI tanpa komentar, berurutan seperti
     * di file. Dipisah dari userIni() supaya semantiknya bisa diuji dengan fixture.
     *
     * @return array<int, string>
     */
    private function kemunculanDirektifDari(string $isiKonf, string $kunci): array
    {
        if (! preg_match_all('/^\s*'.preg_quote($kunci, '/').'\s*=\s*([^\r\n;]*)/m', $isiKonf, $cocok)) {
            return [];
        }

        return array_values(array_map(static fn (string $nilai): string => trim($nilai), $cocok[1]));
    }

    /** Nilai yang benar-benar dipakai PHP: kemunculan TERAKHIR (PHP_INI_PER_DIR, last wins). */
    private function nilaiDirektifDari(string $isiKonf, string $kunci): string
    {
        $semua = $this->kemunculanDirektifDari($isiKonf, $kunci);

        return $semua === [] ? '' : (string) end($semua);
    }

    /** Nilai mentah sebuah direktif di public/.user.ini; string kosong bila tidak ada. */
    private function userIni(string $kunci): string
    {
        $semua = $this->kemunculanDirektifDari($this->userIniKonf, $kunci);

        if ($semua === []) {
            return '';
        }

        $this->assertSame(1, count($semua), sprintf(
            'Direktif "%s" dinyatakan %d kali di %s (nilai: %s). PHP memakai yang terakhir, jadi test ini menolak menebak — nyatakan kunci sekali saja.',
            $kunci,
            count($semua),
            self::USER_INI,
            implode(', ', $semua)
        ));

        return (string) end($semua);
    }

    /** Baris komentar public/.user.ini, digabung untuk pemeriksaan teks. */
    private function komentarUserIni(): string
    {
        $komentar = '';

        foreach (preg_split('/\R/', $this->userIniRaw) ?: [] as $baris) {
            if (preg_match('/^\s*[;#]/', $baris)) {
                $komentar .= $baris."\n";
            }
        }

        return $komentar;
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
     * max: pada temporary_file_upload.rules. Blok array temporary_file_upload dipotong
     * lebih dulu (MINOR-3: rules boleh ditulis multi-baris), lalu komentar per baris
     * dibuang supaya contoh bawaan "| Default: ['required','file','max:12288'] (12MB)"
     * tidak dianggap plafon yang berlaku.
     *
     * @return array{kb: int, baris: int}
     */
    private function stagingRulesMaxKB(): array
    {
        $awal = strpos($this->livewireConfig, "'temporary_file_upload'");

        if ($awal === false) {
            return ['kb' => 0, 'baris' => 0];
        }

        $blok = $this->potongBlokArray($this->livewireConfig, $awal);

        if ($blok === '') {
            return ['kb' => 0, 'baris' => 0];
        }

        $blok = (string) preg_replace('#(//|\#)[^\r\n]*#', '', $blok);

        if (! preg_match("/'rules'\s*=>\s*(?P<nilai>\[[^\]]*\]|'[^']*'|\"[^\"]*\")/s", $blok, $cocok)) {
            return ['kb' => 0, 'baris' => 0];
        }

        if (! preg_match_all('/max:(\d+)/', $cocok['nilai'], $angka)) {
            return ['kb' => 0, 'baris' => 0];
        }

        $posisi = strpos($this->livewireConfig, $cocok['nilai'], $awal);

        return [
            'kb' => max(array_map('intval', $angka[1])),
            'baris' => $posisi === false ? 0 : substr_count(substr($this->livewireConfig, 0, $posisi), "\n") + 1,
        ];
    }

    /**
     * Teks array [...] pertama yang dimulai pada atau setelah $awal, dengan kedalaman
     * kurung dan kesadaran terhadap string kutip maupun komentar.
     */
    private function potongBlokArray(string $isi, int $awal): string
    {
        $buka = strpos($isi, '[', $awal);

        if ($buka === false) {
            return '';
        }

        $kedalaman = 0;
        $kutip = '';
        $panjang = strlen($isi);

        for ($i = $buka; $i < $panjang; $i++) {
            $karakter = $isi[$i];

            if ($kutip !== '') {
                if ($karakter === '\\') {
                    $i++;

                    continue;
                }

                if ($karakter === $kutip) {
                    $kutip = '';
                }

                continue;
            }

            if ($karakter === "'" || $karakter === '"') {
                $kutip = $karakter;

                continue;
            }

            if (($karakter === '/' || $karakter === '#') && ($isi[$i + 1] ?? '') === $karakter) {
                $i += strcspn(substr($isi, $i), "\n") - 1;

                continue;
            }

            if ($karakter === '[') {
                $kedalaman++;

                continue;
            }

            if ($karakter === ']') {
                $kedalaman--;

                if ($kedalaman === 0) {
                    return substr($isi, $buka, $i - $buka + 1);
                }
            }
        }

        return '';
    }

    /**
     * Aturan ukuran berkas terbesar di app/ dan routes/ (satuan KB, sama seperti `max:`
     * validator Laravel), berikut lokasi file:baris supaya pesan gagal actionable.
     *
     * @return array{terbesar: array{kb: int, sumber: array<int, string>>, terhitung: int, dilewati: int}
     */
    private function aturanUkuranBerkasTerbesar(): array
    {
        $terbesar = ['kb' => 0, 'sumber' => []];
        $terhitung = 0;
        $dilewati = 0;

        foreach (self::ARAH_SUMBER as $arah) {
            $iterasi = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->path($arah), FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterasi as $berkas) {
                if (! $berkas->isFile() || $berkas->getExtension() !== 'php') {
                    continue;
                }

                $label = str_replace($this->root.'/', '', $berkas->getPathname());
                $hasil = $this->aturanUkuranBerkas((string) file_get_contents($berkas->getPathname()), $label);

                foreach ($hasil['tercatat'] as $aturan) {
                    $terhitung++;

                    if ($aturan['kb'] > $terbesar['kb']) {
                        $terbesar = ['kb' => $aturan['kb'], 'sumber' => [$aturan['lokasi']]];

                        continue;
                    }

                    if ($aturan['kb'] === $terbesar['kb']) {
                        $terbesar['sumber'][] = $aturan['lokasi'];
                    }
                }

                $dilewati += count($hasil['dilewati']);
            }
        }

        return ['terbesar' => $terbesar, 'terhitung' => $terhitung, 'dilewati' => $dilewati];
    }

    /**
     * Pemindai aturan. Bekerja di atas token PHP (bukan jendela byte) supaya komentar
     * dan string di luar aturan tidak ikut, dan supaya "penanda file" diuji di dalam
     * aturan yang sama:
     *
     *  - `'catatan' => 'nullable|string|max:99999'`  -> nilai, tidak ada penanda -> dilewati
     *  - `['nullable', 'image', 'mimes:jpg', 'max:10240']` -> elemen satu daftar
     *    aturan -> penanda boleh datang dari tetangga terdekat, karena memang satu
     *    aturan yang sama (pola app/Livewire/Mobile/Angket.php::aturanFotoBukti)
     *  - `'required|image|mimes:' . $raster . '|max:10240'` -> konkatenasi variabel
     *    -> tidak bisa dipastikan, dilewati dan dicatat
     *
     * @return array{tercatat: array<int, array{kb: int, lokasi: string}>, dilewati: array<int, array{kb: int, lokasi: string, alasan: string}>}
     */
    private function aturanUkuranBerkas(string $isi, string $label): array
    {
        $tercatat = [];
        $dilewati = [];
        $penanda = implode('|', self::PENANDA_UKUAN_BERKAS);

        $tokens = token_get_all($isi);
        $signifikan = [];

        foreach ($tokens as $idx => $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $signifikan[] = $idx;
        }

        $urutan = array_flip($signifikan);

        foreach ($tokens as $idx => $token) {
            if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }

            if (! preg_match_all('/max:(\d+)/', $token[1], $cocok)) {
                continue;
            }

            $baris = $token[2];
            $posisiDaftar = (int) $urutan[$idx];
            $sebelum = $posisiDaftar > 0 ? $tokens[$signifikan[$posisiDaftar - 1]] : null;
            $sesudah = $posisiDaftar + 1 < count($signifikan) ? $tokens[$signifikan[$posisiDaftar + 1]] : null;
            $konkatenasi = $this->tokenSama($sebelum, '.') || $this->tokenSama($sesudah, '.');

            $teksAturan = $konkatenasi ? $token[1] : $this->teksAturan($tokens, $signifikan, $posisiDaftar);

            foreach ($cocok[1] as $angka) {
                $lokasi = $label.':'.$baris;

                if ($konkatenasi) {
                    $dilewati[] = ['kb' => (int) $angka, 'lokasi' => $lokasi, 'alasan' => 'konkatenasi'];

                    continue;
                }

                if (! preg_match('/\b('.$penanda.')\b/i', $teksAturan)) {
                    $dilewati[] = ['kb' => (int) $angka, 'lokasi' => $lokasi, 'alasan' => 'tanpa penanda berkas'];

                    continue;
                }

                $tercatat[] = ['kb' => (int) $angka, 'lokasi' => $lokasi];
            }
        }

        return ['tercatat' => $tercatat, 'dilewati' => $dilewati];
    }

    /**
     * Teks aturan tempat literal berada. Bila literal adalah ELEMEN array aturan
     * (token sebelumnya "," atau "["), tetangga satu list ikut dibaca; bila literal
     * adalah NILAI dari 'kunci' => ..., hanya teksnya sendiri yang dinilai.
     */
    private function teksAturan(array $tokens, array $signifikan, int $posisiDaftar): string
    {
        $literal = static fn ($i): string => is_array($tokens[$i]) && $tokens[$i][0] === T_CONSTANT_ENCAPSED_STRING ? $tokens[$i][1] : '';
        $teks = $literal($signifikan[$posisiDaftar]);

        // Nilai dari 'kunci' => 'literal': penanda harus ada di string itu sendiri.
        if ($this->tokenSama($this->tokenSebelum($tokens, $signifikan, $posisiDaftar), '=>')) {
            return $teks;
        }

        for ($j = $posisiDaftar - 1; $j >= 0; $j--) {
            $tok = $tokens[$signifikan[$j]];

            if ($this->tokenSama($tok, ',')) {
                continue;
            }

            if ($this->tokenSama($tok, '[') || $this->tokenSama($tok, '(')) {
                break;
            }

            $kiri = $literal($signifikan[$j]);

            if ($kiri === '') {
                break;
            }

            $teks .= ' '.$kiri;
        }

        for ($j = $posisiDaftar + 1; $j < count($signifikan); $j++) {
            $tok = $tokens[$signifikan[$j]];

            if ($this->tokenSama($tok, ',')) {
                continue;
            }

            if ($this->tokenSama($tok, ']') || $this->tokenSama($tok, ')')) {
                break;
            }

            $kanan = $literal($signifikan[$j]);

            if ($kanan === '') {
                break;
            }

            $teks .= ' '.$kanan;
        }

        return $teks;
    }

    private function tokenSebelum(array $tokens, array $signifikan, int $posisiDaftar): mixed
    {
        return $posisiDaftar > 0 ? $tokens[$signifikan[$posisiDaftar - 1]] : null;
    }

    /** Token (array atau string) yang teksnya sama dengan $cari. */
    private function tokenSama(mixed $token, string $cari): bool
    {
        if ($token === null) {
            return false;
        }

        return is_array($token) ? $token[1] === $cari : $token === $cari;
    }
}
