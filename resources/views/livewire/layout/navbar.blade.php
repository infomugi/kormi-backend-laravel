<nav x-data="{ scrolled: false }" @scroll.window="scrolled = (window.pageYOffset > 30)" :class="{ 'py-2.5 shadow-xl bg-white/95 border-slate-200/90': scrolled, 'py-3.5 bg-white/85 border-slate-200/60': !scrolled }" class="fixed top-3 left-1/2 -translate-x-1/2 w-[95%] max-w-[1360px] z-50 transition-all duration-300 rounded-full border glass backdrop-blur-xl">
    <div class="container mx-auto px-6 sm:px-8 flex justify-between items-center">
        <a href="{{ route('beranda') }}" wire:navigate class="flex items-center gap-3 group">
            <img src="{{ asset('assets/image/logo-kormi.png') }}" class="w-8 h-8 sm:w-9 sm:h-9 object-contain group-hover:scale-105 transition-transform" alt="Logo Kormi" />
            <div class="leading-none">
                <div class="flex items-center gap-1.5">
                    <span class="text-base font-black tracking-tight text-slate-900">KORMI</span>
                    <span class="px-1.5 py-0.5 rounded-md bg-emerald-50 text-emerald-700 text-[9px] font-black uppercase tracking-wider">Kab. Bandung</span>
                </div>
                <p class="text-[9px] font-bold text-slate-400 uppercase tracking-widest mt-0.5">Komite Olahraga Masyarakat</p>
            </div>
        </a>

        <!-- Desktop Menu -->
        <div class="hidden lg:flex items-center gap-6">
            @foreach($menuItems as $item)
                @php
                    $isActive = false;
                    if (isset($item['link']) && $item['link'] !== '#' && !str_starts_with($item['link'], '#')) {
                        $isActive = (url()->current() === $item['link']);
                    }
                    if (isset($item['sub'])) {
                        foreach ($item['sub'] as $sub) {
                            if (url()->current() === $sub['link']) {
                                $isActive = true;
                                break;
                            }
                        }
                    }
                @endphp
                <div class="relative group py-2">
                    <a href="{{ $item['link'] ?? '#' }}" {{ isset($item['sub']) || ($item['external'] ?? false) || str_starts_with($item['link'] ?? '', '#') ? '' : 'wire:navigate' }} class="flex items-center gap-1.5 text-[14px] font-extrabold transition-colors cursor-pointer tracking-wide uppercase {{ $isActive ? 'text-emerald-600' : 'text-slate-700 hover:text-emerald-600' }}">
                        <span>{{ $item['name'] }}</span>
                        @if(isset($item['sub']))
                            <i data-lucide="chevron-down" class="w-4 h-4 opacity-60"></i>
                        @endif
                    </a>
                    @if(isset($item['sub']))
                        <div class="absolute top-full left-1/2 -translate-x-1/2 mt-3 w-72 bg-white rounded-2xl shadow-[0_20px_50px_-12px_rgba(0,0,0,0.12)] border border-slate-100 opacity-0 invisible group-hover:opacity-100 group-hover:visible translate-y-2 group-hover:translate-y-0 transition-all duration-200 p-2.5 z-50">
                            @foreach($item['sub'] as $sub)
                                @php
                                    $isSubActive = (url()->current() === $sub['link']);
                                    $isExternal = $sub['external'] ?? false;
                                @endphp
                                <a href="{{ $sub['link'] }}" {{ $isExternal ? '' : 'wire:navigate' }} class="block px-4 py-2.5 text-[13px] rounded-xl transition-all {{ $isSubActive ? 'bg-emerald-50 text-emerald-700 font-extrabold' : 'text-slate-600 font-bold hover:bg-emerald-50/60 hover:text-emerald-600' }}">
                                    {{ $sub['name'] }}
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="flex items-center gap-3">
            @auth
                <!-- User Account & Logout in Desktop Navbar -->
                <div class="hidden lg:flex items-center gap-2 pl-3 border-l border-slate-200">
                    <a href="{{ route('admin.dashboard') }}" wire:navigate class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-emerald-50 text-emerald-800 hover:bg-emerald-100 text-xs font-black uppercase tracking-wider transition-colors">
                        <i data-lucide="layout-dashboard" class="w-3.5 h-3.5 text-emerald-600"></i>
                        <span>CMS</span>
                    </a>
                    <form action="{{ route('admin.keluar') }}" method="POST" class="inline">
                        @csrf
                        <button type="submit" title="Keluar / Logout" class="inline-flex items-center justify-center p-1.5 rounded-full text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                            <i data-lucide="log-out" class="w-4 h-4"></i>
                        </button>
                    </form>
                </div>
            @else
                <a href="{{ route('login') }}" class="hidden lg:inline-flex items-center gap-1.5 px-4 py-1.5 rounded-full bg-gradient-to-r from-emerald-600 to-teal-600 text-white text-xs font-black uppercase tracking-wider shadow-sm hover:shadow-md transition-all active:scale-95">
                    <i data-lucide="lock" class="w-3.5 h-3.5"></i>
                    <span>Masuk</span>
                </a>
            @endauth

            <button @click="$wire.toggleMenu()" class="lg:hidden p-2 text-slate-600 cursor-pointer" aria-label="Toggle menu">
                <i data-lucide="menu" class="w-7 h-7"></i>
            </button>
        </div>
    </div>

    <!-- Mobile Menu -->
    <div x-show="$wire.isMenuOpen" x-transition.opacity class="fixed inset-0 z-[100] bg-slate-900/40 backdrop-blur-sm lg:hidden" @click="$wire.toggleMenu()" style="display: none;"></div>
    
    <div x-show="$wire.isMenuOpen" x-transition:enter="transition ease-out duration-300 transform" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition ease-in duration-300 transform" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full" class="fixed top-0 right-0 h-screen w-[85%] max-w-sm bg-white z-[101] shadow-2xl lg:hidden overflow-y-auto p-6" style="display: none;">
        <div class="flex justify-between items-center mb-8">
            <div class="flex items-center gap-3">
                <img src="{{ asset('assets/image/logo-kormi.png') }}" class="w-8 h-8 object-contain" alt="Logo Kormi" />
                <span class="text-base font-black tracking-tight text-slate-900">KORMI</span>
            </div>
            <button @click="$wire.toggleMenu()" class="p-2 text-slate-500 hover:text-red-500 rounded-full" aria-label="Close menu">
                <i data-lucide="x" class="w-6 h-6"></i>
            </button>
        </div>

        <div class="space-y-6">
            @foreach($menuItems as $item)
                @php
                    $isActiveMobile = false;
                    if (isset($item['link']) && $item['link'] !== '#' && !str_starts_with($item['link'], '#')) {
                        $isActiveMobile = (url()->current() === $item['link']);
                    }
                    if (isset($item['sub'])) {
                        foreach ($item['sub'] as $sub) {
                            if (url()->current() === $sub['link']) {
                                $isActiveMobile = true;
                                break;
                            }
                        }
                    }
                @endphp
                <div class="border-b border-slate-100 pb-4 last:border-0">
                    <a href="{{ $item['link'] ?? '#' }}" {{ isset($item['sub']) || ($item['external'] ?? false) || str_starts_with($item['link'] ?? '', '#') ? '' : 'wire:navigate' }} @click="!{{ isset($item['sub']) ? 'true' : 'false' }} && $wire.toggleMenu()" class="flex items-center justify-between text-base font-bold uppercase tracking-wide {{ $isActiveMobile ? 'text-emerald-600' : 'text-slate-800 hover:text-emerald-600' }}">
                        <span>{{ $item['name'] }}</span>
                    </a>
                    @if(isset($item['sub']))
                        <div class="pl-4 space-y-2 mt-3 border-l-2 border-slate-100">
                            @foreach($item['sub'] as $sub)
                                @php
                                    $isSubActiveMobile = (url()->current() === $sub['link']);
                                    $isExternalSub = $sub['external'] ?? false;
                                @endphp
                                <a href="{{ $sub['link'] }}" {{ $isExternalSub ? '' : 'wire:navigate' }} @click="$wire.toggleMenu()" class="block py-1 text-sm font-semibold transition-colors {{ $isSubActiveMobile ? 'text-emerald-600 font-bold' : 'text-slate-500 hover:text-emerald-600' }}">
                                    {{ $sub['name'] }}
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        @auth
            <!-- Mobile Auth Actions -->
            <div class="mt-8 pt-6 border-t border-slate-100 space-y-3">
                <div class="flex items-center gap-3 px-1 py-1">
                    <div class="w-10 h-10 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center font-black text-sm uppercase">
                        {{ substr(auth()->user()->name ?? 'U', 0, 2) }}
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-bold text-slate-800 truncate">{{ auth()->user()->name }}</p>
                        <p class="text-[11px] font-semibold text-slate-400 truncate">{{ auth()->user()->email }}</p>
                    </div>
                </div>

                <a href="{{ route('admin.dashboard') }}" wire:navigate @click="$wire.toggleMenu()" class="w-full flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl bg-emerald-50 text-emerald-800 hover:bg-emerald-100 font-bold text-sm transition-colors">
                    <i data-lucide="layout-dashboard" class="w-4 h-4 text-emerald-600"></i>
                    <span>Buka Panel CMS</span>
                </a>

                <form action="{{ route('admin.keluar') }}" method="POST" class="w-full">
                    @csrf
                    <button type="submit" class="w-full flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl bg-rose-50 text-rose-600 hover:bg-rose-100 font-bold text-sm transition-colors cursor-pointer">
                        <i data-lucide="log-out" class="w-4 h-4"></i>
                        <span>Keluar (Logout)</span>
                    </button>
                </form>
            </div>
        @else
            <div class="mt-8 pt-6 border-t border-slate-100">
                <a href="{{ route('login') }}" class="w-full flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 text-white font-bold text-sm shadow-sm transition-all">
                    <i data-lucide="lock" class="w-4 h-4"></i>
                    <span>Masuk (Login)</span>
                </a>
            </div>
        @endauth
    </div>
</nav>
