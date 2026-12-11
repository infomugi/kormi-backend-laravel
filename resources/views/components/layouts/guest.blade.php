<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Login - KORMI CMS' }}</title>
    <link rel="icon" type="image/png" href="{{ \App\Models\Core\PengaturanSitus::tautanFavicon() ?? asset('assets/image/favicon.png') }}">
    {{-- Layout autentikasi (masuk/daftar/lupa kata sandi): jangan diindeks. --}}
    <meta name="robots" content="noindex,follow">
    
    <!-- Google Fonts Plus Jakarta Sans / Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <style>
        body { 
            font-family: 'Plus Jakarta Sans', sans-serif; 
        }
        @keyframes spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        .animate-spin-custom {
            animation: spin 0.8s linear infinite;
        }
    </style>
</head>
<body class="h-full bg-slate-50 text-slate-900 antialiased overflow-x-hidden selection:bg-emerald-600 selection:text-white">
    
    {{ $slot }}

    @livewireScripts
</body>
</html>
