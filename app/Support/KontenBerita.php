<?php

namespace App\Support;

/**
 * Format kolom `media_berita.isi_konten` agar terbaca sebagai artikel.
 *
 * Sebagian artikel lama menyimpan PLAIN TEXT dengan newline + baris kosong,
 * bukan HTML. HTML whitespace collapsing membuat seluruh naskah tampil sebagai
 * satu blok padat. Kelas ini hanya menyentuh konten yang benar-benar belum
 * bertag: konten HTML lama dikembalikan byte-identik supaya inline tag seperti
 * <b>, <a>, dan <img> tidak rusak atau ter-escape.
 *
 * Pemakaian:
 *  - tampilan  : Berita::isi_konten_html (accessor)
 *  - simpan    : BeritaForm::simpan()
 */
final class KontenBerita
{
    /**
     * Deteksi tag HTML blok maupun inline (mis. <p>, <b>, <a href>, <img/>).
     * Plain text seperti "5 < 10" tidak cocok karena '<' tidak diikuti huruf.
     */
    private const POLA_TAG_HTML = '/<\/?[a-z][a-z0-9]*(\s|\/|>)/i';

    public static function keHtml(?string $isi): string
    {
        $teks = (string) $isi;

        // Null/string kosong dikembalikan apa adanya — jangan buat <p> kosong.
        if ($teks === '') {
            return $teks;
        }

        // Konten HTML existing harus lolos byte-identik: jangan normalisasi line
        // ending maupun meng-escape apa pun ketika sudah ada tag nyata.
        if (preg_match(self::POLA_TAG_HTML, $teks) === 1) {
            return $teks;
        }

        // Spasi/baris kosong saja tidak perlu dibungkus paragraf kosong.
        if (trim($teks) === '') {
            return $teks;
        }

        $teks = str_replace(["\r\n", "\r"], "\n", $teks);

        // Cabang ini dijamin bebas tag, jadi escape satu kali tidak akan
        // menghasilkan double-escape.
        $teks = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $teks);

        // Baris kosong memisahkan paragraf; newline tunggal di dalam paragraf
        // dipertahankan sebagai <br> sesuai penulisan editor.
        $blok = preg_split('/\n\s*\n/', $teks) ?: [];
        $paragraf = [];

        foreach ($blok as $isiBlok) {
            if ($isiBlok === '') {
                continue;
            }

            $paragraf[] = '<p>' . str_replace("\n", '<br>', $isiBlok) . '</p>';
        }

        // Tanpa newline tetap dibungkus satu <p>: spasi visual sama karena
        // margin paragraf terakhir dinolkan di CSS, tetapi semantiknya benar.
        return implode("\n", $paragraf);
    }
}
