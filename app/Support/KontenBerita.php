<?php

namespace App\Support;

/**
 * Format kolom `media_berita.isi_konten` agar terbaca sebagai artikel.
 *
 * Sebagian artikel lama menyimpan PLAIN TEXT dengan newline + baris kosong,
 * namun sudah memakai tag inline seperti <strong>, <em>, dan <a> dari editor.
 * HTML whitespace collapsing membuat seluruh naskah tampil sebagai satu blok
 * padat. Kelas ini:
 *
 *  - mengembalikan konten yang SUDAH punya tag blok (mis. <p>, <div>, <h2>,
 *    <ul>) byte-identik, karena strukturnya sudah final;
 *  - membungkus konten tanpa tag blok ke dalam <p> per baris kosong dan <br>
 *    untuk newline tunggal, TANPA merusak tag inline yang sudah ada;
 *  - meng-escape teks yang mirip tag (`5 < 10`, `&` bukan entity) agar aman,
 *    sambil mempertahankan entity valid seperti `&nbsp;` dan `&amp;`.
 *
 * Konten berasal dari editor admin sehingga diperlakukan sebagai HTML
 * tepercaya — sama seperti cabang HTML-existing pada versi sebelumnya.
 *
 * Dipakai hanya di sisi render lewat Berita::isi_konten_html; kolom database
 * tetap menyimpan naskah mentah apa adanya.
 */
final class KontenBerita
{
    /**
     * Tag blok: bila salah satunya ada, struktur HTML dianggap sudah final dan
     * dikembalikan apa adanya. `<br>` sengaja TIDAK masuk daftar ini: baris
     * kosong pada naskah yang hanya memakai <br> tetap harus menjadi paragraf.
     */
    private const POLA_TAG_BLOK = '/<\/?(?:p|div|h[1-6]|ul|ol|li|blockquote|pre|table|thead|tbody|tfoot|tr|td|th|figure|figcaption|section|article|aside|main|form|iframe|video|audio|canvas|dl|dd|dt|hr)(?:\s|\/|>)/i';

    /**
     * Satu tag utuh (inline/blok/komentar/CDATA) untuk dipisahkan dari teks.
     * Segmen tag tidak pernah di-escape agar markup editor tetap byte-identik.
     */
    private const POLA_TAG_UTUH = '/(<(?:\/?[a-z][a-z0-9]*(?:\s[^<>]*)?\/?|!--[\s\S]*?--|!\[CDATA[\s\S]*?\]\])>)/i';

    public static function keHtml(?string $isi): string
    {
        $teks = (string) $isi;

        // Null/string kosong dikembalikan apa adanya — jangan buat <p> kosong.
        if ($teks === '') {
            return $teks;
        }

        // Konten dengan tag blok sudah terstruktur: jangan normalisasi line
        // ending maupun meng-escape apa pun.
        if (preg_match(self::POLA_TAG_BLOK, $teks) === 1) {
            return $teks;
        }

        // Spasi/baris kosong saja tidak perlu dibungkus paragraf kosong.
        if (trim($teks) === '') {
            return $teks;
        }

        $teks = str_replace(["\r\n", "\r"], "\n", $teks);
        $teks = self::escapeTeksDiLuarTag($teks);

        // Baris kosong memisahkan paragraf; newline tunggal di dalam paragraf
        // dipertahankan sebagai <br> sesuai penulisan editor.
        $blok = preg_split('/\n\s*\n/', $teks) ?: [];
        $paragraf = [];

        foreach ($blok as $isiBlok) {
            if (trim($isiBlok) === '') {
                continue;
            }

            $paragraf[] = '<p>' . str_replace("\n", '<br>', $isiBlok) . '</p>';
        }

        // Tanpa newline tetap dibungkus satu <p>: spasi visual sama karena
        // margin paragraf terakhir dinolkan di CSS, tetapi semantiknya benar.
        return implode("\n", $paragraf);
    }

    /**
     * Escape hanya teks di antara tag: `&` yang bukan entity valid menjadi
     * `&amp;`, dan `<` yang tidak mengawali tag menjadi `&lt;`. Tag inline
     * (<strong>, <em>, <a href>, <span>, <code>, ...) tidak disentuh.
     */
    private static function escapeTeksDiLuarTag(string $teks): string
    {
        $bagian = preg_split(self::POLA_TAG_UTUH, $teks, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $hasil = '';

        foreach ($bagian as $indeks => $segmen) {
            // preg_split dengan DELIM_CAPTURE menaruh tag pada indeks ganjil.
            if ($indeks % 2 === 1) {
                $hasil .= $segmen;
                continue;
            }

            $hasil .= self::escapeTeks($segmen);
        }

        return $hasil;
    }

    private static function escapeTeks(string $teks): string
    {
        // Jangan double-escape entity yang valid: &amp; &nbsp; &#39; &#x27; dst.
        $teks = (string) preg_replace(
            '/&(?!#[0-9]{1,7};|#x[0-9a-fA-F]{1,6};|[a-zA-Z][a-zA-Z0-9]{1,31};)/',
            '&amp;',
            $teks
        );

        // Escape '<' yang bukan pembuka tag/komentar/CDATA. '>' aman di teks.
        return (string) preg_replace(
            '/<(?![\/]?[a-z][a-z0-9]*(?:\s|\/|>)|!--|!\[CDATA)/i',
            '&lt;',
            $teks
        );
    }
}
