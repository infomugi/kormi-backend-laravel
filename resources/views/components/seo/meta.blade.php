{{--
    Meta tag SEO + share preview (Open Graph / Twitter Card / JSON-LD).

    Dipakai di dalam <head> lewat slot `head` pada layout
    (lihat resources/views/components/layouts/app.blade.php dan mobile.blade.php):

        <x-slot:head>
            <x-seo.meta title="..." description="..." image="..." :canonical="..." type="article" />
        </x-slot:head>

    Komponen ini TIDAK mencetak <title>; judul halaman tetap milik layout supaya
    tidak pernah ada dua <title>. Nilai kosong dilewati, bukan dicetak kosong.
--}}
@props([
    'title',
    'description' => null,
    'image' => null,
    'imageAlt' => null,
    'canonical' => null,
    'type' => 'website',
    'publishedAt' => null,
    'modifiedAt' => null,
    'section' => null,
    'author' => null,
    'siteName' => 'KORMI Kabupaten Bandung',
    'locale' => 'id_ID',
    'publisherLogo' => asset('assets/image/logo-kormi.png'),
    // Halaman publik: index,follow. Halaman autentikasi/area admin mengirim
    // "noindex,follow" lewat prop ini.
    'robots' => 'index,follow,max-image-preview:large',
    // Rel prev/next hanya dicetak bila halaman menyediakan URL tetangganya.
    'prevUrl' => null,
    'nextUrl' => null,
])

@php
    $rapikan = static function ($teks, int $maks): string {
        $teks = (string) $teks;

        if (trim($teks) === '') {
            return '';
        }

        $teks = html_entity_decode(strip_tags($teks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $teks = trim((string) preg_replace('/\s+/u', ' ', $teks));

        // Str::limit menambahkan "..." di luar batas, jadi sisakan 3 karakter
        // supaya total (termasuk elipsis) tidak pernah melewati $maks.
        if (mb_strlen($teks) <= $maks) {
            return $teks;
        }

        return rtrim((string) \Illuminate\Support\Str::limit($teks, max(1, $maks - 3), '...'));
    };

    $waktuIso = static function ($nilai): ?string {
        if (blank($nilai)) {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($nilai)->toIso8601String();
        } catch (\Throwable $e) {
            return null;
        }
    };

    $judul = trim((string) $title);
    $deskripsi = $rapikan($description, 160);
    $kanonik = trim((string) $canonical);

    // Satu sumber gambar bawaan: config('seo.default_image'). Path kosong atau
    // null jatuh ke gambar bermerek 1200x630, bukan membiarkan og:image hilang.
    $gambarBawaan = asset(config('seo.default_image', 'assets/image/og-default.jpg'));
    $gambar = trim((string) $image) ?: $gambarBawaan;
    $altGambar = $rapikan($imageAlt, 200);
    $bagian = $rapikan($section, 120);
    $penulis = $rapikan($author, 120) ?: $siteName;
    $metaRobot = trim((string) $robots) ?: 'index,follow,max-image-preview:large';
    $sebelumnya = trim((string) $prevUrl);
    $berikutnya = trim((string) $nextUrl);
    $terbitIso = $waktuIso($publishedAt);
    $ubahIso = $waktuIso($modifiedAt);

    // Dimensi logo publisher untuk JSON-LD. Dibaca dari berkas asli bila tersedia;
    // nilai cadangan mengikuti ukuran assets/image/logo-kormi.png (1125x1140).
    $jalurLogo = parse_url((string) $publisherLogo, PHP_URL_PATH);
    $berkasLogo = $jalurLogo ? public_path(ltrim($jalurLogo, '/')) : null;
    $ukuranLogo = ($berkasLogo && is_file($berkasLogo)) ? @getimagesize($berkasLogo) : null;
    $lebarLogo = $ukuranLogo[0] ?? 1125;
    $tinggiLogo = $ukuranLogo[1] ?? 1140;

    $ld = null;

    if ($type === 'article' && $terbitIso) {
        $ld = [
            '@context' => 'https://schema.org',
            '@type' => 'NewsArticle',
            'headline' => (string) \Illuminate\Support\Str::limit($judul, 110),
            'datePublished' => $terbitIso,
            'dateModified' => $ubahIso ?: $terbitIso,
            'inLanguage' => 'id-ID',
            'author' => [
                '@type' => 'Person',
                'name' => $penulis,
            ],
            'publisher' => [
                '@type' => 'Organization',
                'name' => $siteName,
                'logo' => [
                    '@type' => 'ImageObject',
                    'url' => $publisherLogo,
                    'width' => $lebarLogo,
                    'height' => $tinggiLogo,
                ],
            ],
        ];

        if ($deskripsi !== '') {
            $ld['description'] = $deskripsi;
        }

        if ($gambar !== '') {
            $ld['image'] = $gambar;
        }

        if ($kanonik !== '') {
            $ld['mainEntityOfPage'] = [
                '@type' => 'WebPage',
                '@id' => $kanonik,
            ];
        }

        if ($bagian !== '') {
            $ld['articleSection'] = $bagian;
        }
    }
@endphp

@if($deskripsi !== '')
    <meta name="description" content="{{ $deskripsi }}">
@endif
@if($kanonik !== '')
    <link rel="canonical" href="{{ $kanonik }}">
@endif
@if($sebelumnya !== '')
    <link rel="prev" href="{{ $sebelumnya }}">
@endif
@if($berikutnya !== '')
    <link rel="next" href="{{ $berikutnya }}">
@endif
<meta name="robots" content="{{ $metaRobot }}">

<meta property="og:site_name" content="{{ $siteName }}">
<meta property="og:locale" content="{{ $locale }}">
<meta property="og:type" content="{{ $type }}">
@if($judul !== '')
    <meta property="og:title" content="{{ $judul }}">
@endif
@if($deskripsi !== '')
    <meta property="og:description" content="{{ $deskripsi }}">
@endif
@if($kanonik !== '')
    <meta property="og:url" content="{{ $kanonik }}">
@endif
@if($gambar !== '')
    <meta property="og:image" content="{{ $gambar }}">
@endif
@if($gambar !== '' && $altGambar !== '')
    <meta property="og:image:alt" content="{{ $altGambar }}">
@endif
@if($type === 'article')
    @if($terbitIso)
        <meta property="article:published_time" content="{{ $terbitIso }}">
    @endif
    @if($ubahIso)
        <meta property="article:modified_time" content="{{ $ubahIso }}">
    @endif
    @if($bagian !== '')
        <meta property="article:section" content="{{ $bagian }}">
    @endif
@endif

<meta name="twitter:card" content="summary_large_image">
@if($judul !== '')
    <meta name="twitter:title" content="{{ $judul }}">
@endif
@if($deskripsi !== '')
    <meta name="twitter:description" content="{{ $deskripsi }}">
@endif
@if($gambar !== '')
    <meta name="twitter:image" content="{{ $gambar }}">
@endif
@if($gambar !== '' && $altGambar !== '')
    <meta name="twitter:image:alt" content="{{ $altGambar }}">
@endif

@if($ld !== null)
    <script type="application/ld+json">{!! json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endif
