<div class="space-y-6">
    <!-- FLASH NOTIFICATION: hasil isian langsung tab Rekap Duta -->
    @if(session()->has('pesan'))
        <div class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200/80 text-emerald-800 text-xs sm:text-sm font-bold flex items-center justify-between shadow-xs animate-in fade-in slide-in-from-top-2 duration-200">
            <div class="flex items-center gap-3">
                <div class="w-7 h-7 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0">
                    <i data-lucide="check" class="w-4 h-4"></i>
                </div>
                <span>{{ session('pesan') }}</span>
            </div>
            <button type="button" @click="$el.parentElement.remove()" class="text-emerald-500 hover:text-emerald-800 p-1.5 rounded-lg transition-colors cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
    @endif

    @if(session()->has('error'))
        <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200/80 text-rose-800 text-xs sm:text-sm font-bold flex items-center justify-between shadow-xs animate-in fade-in slide-in-from-top-2 duration-200">
            <div class="flex items-center gap-3">
                <div class="w-7 h-7 rounded-xl bg-rose-100 text-rose-700 flex items-center justify-center shrink-0">
                    <i data-lucide="alert-triangle" class="w-4 h-4"></i>
                </div>
                <span>{{ session('error') }}</span>
            </div>
            <button type="button" @click="$el.parentElement.remove()" class="text-rose-500 hover:text-rose-800 p-1.5 rounded-lg transition-colors cursor-pointer">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
    @endif

    <!-- Header -->
    <x-ui.header
        title="Monitoring Survei APMO per Wilayah"
        subtitle="Pantau kecamatan dan desa/kelurahan yang sudah atau belum mengirim isian angket survei APMO. Buka baris kecamatan untuk melihat desanya, lalu buka desa untuk melihat daftar isian surveinya. Tab Rekap Duta memantau kepemilikan duta per desa, termasuk desa tanpa duta dan desa dengan lebih dari satu duta. Baris merah pada tabel wilayah menandakan belum ada isian; pada Rekap Duta, warna menandai desa tanpa duta atau duta ganda."
        icon="map-pinned"
        badge="APMO Coverage"
    >
        <x-slot:actions>
            {{-- Binding mentah (:href) supaya URL hanya di-escape sekali oleh komponen button.
                 Dengan href="{{ ... }}" nilai sudah ter-escape saat atribut dikompilasi, lalu
                 komponen meng-escape lagi sehingga "&" menjadi "&amp;amp;" dan browser hanya
                 mengirim parameter pertama (level) — tombol desa/isian pun rusak. --}}
            @if($urlEksporRekap)
                <x-ui.button
                    :href="$urlEksporRekap"
                    variant="emerald"
                    icon="file-spreadsheet"
                    title="Unduh rekap {{ ['kecamatan' => 'kecamatan', 'desa' => 'desa/kelurahan', 'duta' => 'duta'][$tab] ?? 'wilayah' }} yang sedang tampil ke berkas Excel"
                >
                    Ekspor Excel
                </x-ui.button>
            @endif
            <x-ui.button href="{{ route('admin.partisipasi.statistik') }}" variant="secondary" icon="bar-chart-3">
                Statistik APMO
            </x-ui.button>
            <x-ui.button href="{{ route('admin.partisipasi.log') }}" variant="secondary" icon="list">
                Log Partisipasi
            </x-ui.button>
        </x-slot:actions>
    </x-ui.header>

    <!-- Ringkasan -->
    @if($tab === 'duta')
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
            <x-ui.stat-card
                title="Total Duta"
                :value="number_format($ringkasan['totalDuta'])"
                icon="award"
                description="Duta disetujui dan aktif"
            />
            <x-ui.stat-card
                title="Desa Punya Duta"
                :value="number_format($ringkasan['desaPunyaDuta'])"
                icon="users"
                :description="'dari ' . number_format($ringkasan['desaTotal']) . ' desa/kelurahan'"
            />
            <x-ui.stat-card
                title="Desa Tanpa Duta"
                :value="number_format($ringkasan['desaTanpaDuta'])"
                icon="user-x"
                description="Belum ada duta aktif"
            />
            <x-ui.stat-card
                title="Desa Duta Ganda"
                :value="number_format($ringkasan['desaDutaGanda'])"
                icon="users-round"
                description="Memiliki lebih dari satu duta"
            />
        </div>
        {{-- Kartu "Desa Tanpa Duta" bernilai benar hanya bila pembaca tahu definisi yang dipakai:
             pendaftar menunggu/ditolak dan duta nonaktif memang tidak dihitung. --}}
        <p class="px-1 -mt-3 text-[11px] font-semibold text-slate-500">
            Duta dihitung: disetujui &amp; aktif
        </p>
    @else
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
            <x-ui.stat-card
                title="Total Isian Survei"
                :value="number_format($ringkasan['totalIsian'])"
                icon="clipboard-list"
                description="Seluruh jawaban angket APMO"
            />
            <x-ui.stat-card
                title="Kecamatan Terisi"
                :value="number_format($ringkasan['kecamatanTerisi'])"
                icon="map-pin"
                :description="'dari ' . number_format($ringkasan['kecamatanTotal']) . ' kecamatan'"
            />
            <x-ui.stat-card
                title="Desa Terisi"
                :value="number_format($ringkasan['desaTerisi'])"
                icon="map"
                :description="'dari ' . number_format($ringkasan['desaTotal']) . ' desa/kelurahan'"
            />
            <x-ui.stat-card
                title="Kecamatan Belum Input"
                :value="number_format($ringkasan['kecamatanBelum'])"
                icon="alert-triangle"
                description="Ditandai merah pada tabel"
            />
        </div>
    @endif

    @if($tab !== 'duta' && $ringkasan['isianTanpaMaster'] > 0)
        <x-ui.alert type="warning" title="Sebagian isian tidak mengenali wilayah master">
            {{ number_format($ringkasan['isianTanpaMaster']) }} isian survei memakai nama kecamatan yang tidak cocok dengan data master wilayah, sehingga tidak masuk hitungan tabel di bawah.
        </x-ui.alert>
    @endif

    <!-- Filter -->
    <div class="bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-xs">
        <div class="flex flex-col lg:flex-row lg:items-center gap-3">
            <div class="inline-flex self-start rounded-xl border border-slate-200 bg-slate-50 p-1 text-xs font-bold">
                <button type="button" wire:click="pilihTab('kecamatan')"
                    class="px-3.5 py-2 rounded-lg transition cursor-pointer {{ $tab === 'kecamatan' ? 'bg-white text-emerald-700 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    Kecamatan
                    <span class="ml-1 text-[10px] font-black {{ $tab === 'kecamatan' ? 'text-emerald-600' : 'text-slate-400' }}">{{ $ringkasan['kecamatanTotal'] }}</span>
                </button>
                <button type="button" wire:click="pilihTab('desa')"
                    class="px-3.5 py-2 rounded-lg transition cursor-pointer {{ $tab === 'desa' ? 'bg-white text-emerald-700 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    Desa / Kelurahan
                    <span class="ml-1 text-[10px] font-black {{ $tab === 'desa' ? 'text-emerald-600' : 'text-slate-400' }}">{{ $ringkasan['desaTotal'] }}</span>
                </button>
                <button type="button" wire:click="pilihTab('duta')"
                    class="px-3.5 py-2 rounded-lg transition cursor-pointer {{ $tab === 'duta' ? 'bg-white text-emerald-700 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    Rekap Duta
                    <span class="ml-1 text-[10px] font-black {{ $tab === 'duta' ? 'text-emerald-600' : 'text-slate-400' }}">{{ $ringkasan['totalDuta'] }}</span>
                </button>
            </div>

            <div class="flex-1">
                <x-form.input
                    wire:model.live.debounce.300ms="cari"
                    placeholder="{{ $tab === 'duta' ? 'Cari desa/kelurahan atau kecamatan...' : 'Cari nama kecamatan atau desa/kelurahan...' }}"
                    icon="search"
                    size="sm"
                />
            </div>

            @if($tab === 'duta')
                <div class="inline-flex self-start rounded-xl border border-slate-200 bg-slate-50 p-1 text-[11px] font-bold">
                    <button type="button" wire:click="pilihStatusDuta('semua')"
                        class="px-3 py-1.5 rounded-lg transition cursor-pointer {{ $statusDuta === 'semua' ? 'bg-white text-emerald-700 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                        Semua
                    </button>
                    <button type="button" wire:click="pilihStatusDuta('tanpa')"
                        class="px-3 py-1.5 rounded-lg transition cursor-pointer {{ $statusDuta === 'tanpa' ? 'bg-white text-rose-700 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                        Tanpa duta
                        <span class="ml-1 text-[10px] font-black {{ $statusDuta === 'tanpa' ? 'text-rose-600' : 'text-slate-400' }}">{{ number_format($ringkasan['desaTanpaDuta']) }}</span>
                    </button>
                    <button type="button" wire:click="pilihStatusDuta('ganda')"
                        class="px-3 py-1.5 rounded-lg transition cursor-pointer {{ $statusDuta === 'ganda' ? 'bg-white text-amber-700 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                        Duta ganda
                        <span class="ml-1 text-[10px] font-black {{ $statusDuta === 'ganda' ? 'text-amber-600' : 'text-slate-400' }}">{{ number_format($ringkasan['desaDutaGanda']) }}</span>
                    </button>
                </div>
            @else
                <div class="flex items-center gap-3 text-[11px] font-bold text-slate-500">
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2 h-2 rounded-full bg-emerald-500"></span> Sudah input
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2 h-2 rounded-full bg-rose-500"></span> Belum input
                    </span>
                </div>
            @endif
        </div>
    </div>

    @if($tab === 'duta')
    <!-- Tabel Rekap Duta -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs sm:text-sm">
                <thead class="bg-slate-50 border-b border-slate-100 text-slate-500 text-[11px] uppercase tracking-wider">
                    <tr>
                        <th class="p-4">
                            <button type="button" wire:click="urutkan('nama')" class="inline-flex items-center gap-1 font-bold uppercase tracking-wider hover:text-emerald-700 transition cursor-pointer">
                                Desa / Kelurahan
                                @if($urut === 'nama')
                                    <i data-lucide="{{ $arah === 'asc' ? 'arrow-up' : 'arrow-down' }}" class="w-3.5 h-3.5"></i>
                                @else
                                    <i data-lucide="chevrons-up-down" class="w-3.5 h-3.5 opacity-40"></i>
                                @endif
                            </button>
                        </th>
                        <th class="p-4">Kecamatan</th>
                        <th class="p-4 text-center">
                            <button type="button" wire:click="urutkan('total')" class="inline-flex items-center gap-1 font-bold uppercase tracking-wider hover:text-emerald-700 transition cursor-pointer">
                                Jumlah Duta
                                @if($urut === 'total')
                                    <i data-lucide="{{ $arah === 'asc' ? 'arrow-up' : 'arrow-down' }}" class="w-3.5 h-3.5"></i>
                                @else
                                    <i data-lucide="chevrons-up-down" class="w-3.5 h-3.5 opacity-40"></i>
                                @endif
                            </button>
                        </th>
                        <th class="p-4">Duta Olahraga</th>
                        <th class="p-4">Bank</th>
                        <th class="p-4">No Rekening</th>
                        <th class="p-4 text-center">Status</th>
                        <th class="p-4 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @php
                        // Opsi <select> untuk sel Bank. Daftarnya sama dengan formulir pendaftaran
                        // duta; bank lama di luar daftar (data import) tetap diselipkan supaya
                        // pilihan yang sedang terisi tidak hilang dari dropdown.
                        $opsiBank = static function (string $terpakai): array {
                            $daftar = \App\Livewire\Frontend\Kormi\Tentang\DutaOlahragaDaftar::DAFTAR_BANK;

                            if ($terpakai !== '' && ! in_array($terpakai, $daftar, true)) {
                                array_unshift($daftar, $terpakai);
                            }

                            return array_merge(
                                [['value' => '', 'label' => '— belum diisi —']],
                                array_map(static fn (string $bank): array => ['value' => $bank, 'label' => $bank], $daftar)
                            );
                        };
                    @endphp
                    @forelse($barisDuta as $item)
                        @php
                            $jumlahDuta = (int) ($item['jumlah_duta'] ?? 0);
                            $warnaBaris = $jumlahDuta === 0 ? 'bg-rose-50/70 hover:bg-rose-50' : ($jumlahDuta > 1 ? 'bg-amber-50/60 hover:bg-amber-50' : 'hover:bg-slate-50/60');
                            $varianStatus = $jumlahDuta === 0 ? 'rose' : ($jumlahDuta > 1 ? 'amber' : 'emerald');
                            $dutaId = (string) ($item['duta_id'] ?? '');
                        @endphp
                        <tr wire:key="duta-{{ $item['kunci_baris'] }}" class="transition-colors {{ $warnaBaris }}">
                            <td class="p-4">
                                <div class="flex items-center gap-1.5">
                                    <span class="font-extrabold {{ $jumlahDuta === 0 ? 'text-rose-700' : 'text-slate-900' }}">{{ $item['nama'] }}</span>
                                    @if($item['jenis'] === 'Kelurahan')
                                        <span class="px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[9px] font-bold uppercase tracking-wide">Kelurahan</span>
                                    @endif
                                </div>
                            </td>
                            <td class="p-4">
                                <span class="text-slate-600 font-semibold">{{ $item['wilayah'] ? 'Kec. ' . $item['wilayah'] : '-' }}</span>
                            </td>
                            <td class="p-4 text-center">
                                <span class="inline-flex min-w-[2rem] justify-center px-2.5 py-1 rounded-xl font-black {{ $jumlahDuta === 0 ? 'bg-rose-100 text-rose-700' : ($jumlahDuta > 1 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-800') }}">
                                    {{ number_format($jumlahDuta) }}
                                </span>
                            </td>
                            <td class="p-4">
                                @if($dutaId !== '')
                                    <x-table.editable-cell
                                        :model-id="$dutaId"
                                        field="nama_lengkap"
                                        :value="$item['duta']"
                                        placeholder="Klik untuk ubah nama"
                                    >
                                        <span class="text-slate-700">{{ $item['duta'] }}</span>
                                    </x-table.editable-cell>
                                @else
                                    <span class="italic text-slate-400" title="Belum ada Duta Olahraga aktif">&mdash;</span>
                                @endif
                            </td>
                            <td class="p-4">
                                @if($dutaId !== '')
                                    <x-table.editable-cell
                                        :model-id="$dutaId"
                                        field="nama_bank"
                                        type="select"
                                        :options="$opsiBank((string) $item['nama_bank'])"
                                        :value="$item['nama_bank']"
                                        placeholder="Pilih bank"
                                    >
                                        {{-- slot dibaca duluan oleh komponen, jadi nilai kosong
                                             harus digambar sendiri: tanpa ini sel bank tanpa data
                                             tampil hampa, bukan tanda kosong seperti kolom lainnya --}}
                                        @if((string) $item['nama_bank'] !== '')
                                            <span class="font-bold text-slate-700">{{ $item['nama_bank'] }}</span>
                                        @else
                                            <span class="italic text-slate-400">&mdash;</span>
                                        @endif
                                    </x-table.editable-cell>
                                @else
                                    <span class="italic text-slate-400" title="Belum ada Duta Olahraga aktif">&mdash;</span>
                                @endif
                            </td>
                            <td class="p-4">
                                @if($dutaId !== '')
                                    {{-- tipe "text", bukan "number": sebagian bank memakai nomor berawal
                                         nol yang hilang kalau inputnya angka. --}}
                                    <x-table.editable-cell
                                        :model-id="$dutaId"
                                        field="nomor_rekening"
                                        :value="$item['nomor_rekening']"
                                        placeholder="Klik untuk isi rekening"
                                    >
                                        {{-- font-mono + spasi lebar: nomor rekening dibaca per digit, bukan sebagai angka --}}
                                        @if((string) $item['nomor_rekening'] !== '')
                                            <span class="font-mono text-[11px] sm:text-xs tracking-wide text-slate-700">{{ $item['nomor_rekening'] }}</span>
                                        @else
                                            <span class="italic text-slate-400">&mdash;</span>
                                        @endif
                                    </x-table.editable-cell>
                                @else
                                    <span class="italic text-slate-400" title="Belum ada Duta Olahraga aktif">&mdash;</span>
                                @endif
                            </td>
                            <td class="p-4 text-center">
                                <x-ui.badge :variant="$varianStatus" :dot="true" size="sm">
                                    {{ \App\Support\KolomLaporanApmo::statusDuta($jumlahDuta) }}
                                </x-ui.badge>
                            </td>
                            <td class="p-4 text-right whitespace-nowrap">
                                @if($dutaId !== '')
                                    <x-ui.button
                                        variant="secondary"
                                        size="sm"
                                        icon="pencil"
                                        wire:click="bukaFormProfil('{{ $dutaId }}')"
                                        title="Ubah profil lengkap duta {{ $item['duta'] }} tanpa pindah halaman"
                                    >
                                        Edit Profil
                                    </x-ui.button>
                                @else
                                    <span class="italic text-slate-400 text-[11px]">&mdash;</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="p-10 text-center">
                                <i data-lucide="inbox" class="w-8 h-8 mx-auto text-slate-300"></i>
                                <p class="mt-2 text-sm font-bold text-slate-600">Tidak ada desa yang cocok</p>
                                <p class="text-xs text-slate-400 mt-0.5">
                                    @if(trim($cari) !== '')
                                        Ubah kata kunci pencarian atau kosongkan kolom cari.
                                    @elseif($statusDuta === 'tanpa')
                                        Seluruh desa/kelurahan sudah memiliki duta.
                                    @elseif($statusDuta === 'ganda')
                                        Tidak ada desa/kelurahan dengan lebih dari satu duta.
                                    @else
                                        Data master desa/kelurahan belum tersedia.
                                    @endif
                                </p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 py-3 border-t border-slate-100 bg-slate-50/60 text-[11px] font-semibold text-slate-500">
            {{ number_format(count($barisDuta)) }} baris duta dari {{ number_format(count($baris)) }} desa/kelurahan ·
            Satu baris untuk tiap duta; desa dengan lebih dari satu duta berulang supaya rekening tidak tertukar ·
            Duta dihitung dari pendaftaran yang disetujui dan aktif ·
            Klik judul kolom "Desa / Kelurahan" atau "Jumlah Duta" untuk mengurutkan ·
            Klik sel nama duta, bank, atau nomor rekening untuk mengubahnya langsung; Enter simpan, Esc batal ·
            Tombol "Edit Profil" membuka formulir lengkap duta (identitas, kontak, prestasi, bank, foto).
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL: EDIT PROFIL DUTA                                   -->
    <!-- ========================================================= -->
    @if($tampilkanModalProfil)
        <div
            class="fixed inset-0 z-50 flex items-start sm:items-center justify-center p-3 sm:p-4 overflow-y-auto bg-slate-900/60 backdrop-blur-xs animate-in fade-in duration-200"
            @keydown.window.escape="tutupFormProfil()"
        >
            {{-- Klik di luar panel menutup modal; klik di dalam panel tidak merambat ke sini. --}}
            <div x-data @click.self="tutupFormProfil()" class="w-full max-w-4xl my-4">
                <div class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-slate-100 overflow-hidden">
                    <div class="px-5 sm:px-7 py-4 border-b border-slate-100 bg-gradient-to-r from-emerald-50 to-teal-50/70 flex items-start justify-between gap-3">
                        <div class="flex items-start gap-3 min-w-0">
                            <div class="w-10 h-10 rounded-2xl bg-white text-emerald-700 flex items-center justify-center shrink-0 border border-emerald-100 shadow-2xs">
                                <i data-lucide="id-card" class="w-5 h-5"></i>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm sm:text-base font-black text-slate-900 truncate">Edit Profil Duta Olahraga</h3>
                                <p class="text-[11px] sm:text-xs text-slate-500 font-semibold truncate">{{ $profilNama }}</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            wire:click="tutupFormProfil"
                            class="p-2 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-white/70 transition-colors cursor-pointer shrink-0"
                            title="Tutup tanpa menyimpan"
                        >
                            <i data-lucide="x" class="w-4 h-4"></i>
                        </button>
                    </div>

                    @if($errors->any())
                        <div class="mx-5 sm:mx-7 mt-4 p-3 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-bold flex items-start gap-2.5">
                            <i data-lucide="alert-circle" class="w-4 h-4 text-rose-600 shrink-0 mt-0.5"></i>
                            <div>
                                <span class="block text-rose-900">Data belum tersimpan</span>
                                <ul class="list-disc list-inside mt-0.5 space-y-0.5 font-semibold text-rose-700">
                                    @foreach($errors->all() as $pesanKesalahan)
                                        <li>{{ $pesanKesalahan }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    @endif

                    <form wire:submit.prevent="simpanProfil" class="p-5 sm:p-7 space-y-6">
                        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                            <div class="lg:col-span-7 space-y-4">
                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                    <div class="sm:col-span-2">
                                        <x-form.field label="Nama Lengkap" name="nama_lengkap" :required="true">
                                            <x-form.input name="nama_lengkap" wire:model="nama_lengkap" placeholder="Nama duta olahraga" icon="user" />
                                        </x-form.field>
                                    </div>
                                    <div>
                                        <x-form.field label="Jenis Kelamin" name="jenis_kelamin" :required="true">
                                            <x-form.select name="jenis_kelamin" wire:model="jenis_kelamin">
                                                <option value="L">Laki-laki</option>
                                                <option value="P">Perempuan</option>
                                            </x-form.select>
                                        </x-form.field>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <x-form.field label="Tempat Lahir" name="tempat_lahir">
                                        <x-form.input name="tempat_lahir" wire:model="tempat_lahir" placeholder="Contoh: Bandung" icon="map-pin" />
                                    </x-form.field>
                                    <x-form.field label="Tanggal Lahir" name="tanggal_lahir">
                                        <x-form.datepicker name="tanggal_lahir" wire:model="tanggal_lahir" :enableTime="false" dateFormat="Y-m-d" altFormat="j F Y" placeholder="Pilih tanggal lahir..." />
                                    </x-form.field>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <x-form.field label="Pekerjaan / Profesi" name="pekerjaan_profesi">
                                        <x-form.input name="pekerjaan_profesi" wire:model="pekerjaan_profesi" placeholder="Contoh: Guru Olahraga" icon="briefcase" />
                                    </x-form.field>
                                    <x-form.field label="Pendidikan Terakhir" name="pendidikan_terakhir">
                                        <x-form.select name="pendidikan_terakhir" wire:model="pendidikan_terakhir">
                                            <option value="">— belum diisi —</option>
                                            @foreach($pendidikanModal as $jenjang)
                                                <option value="{{ $jenjang }}">{{ $jenjang }}</option>
                                            @endforeach
                                        </x-form.select>
                                    </x-form.field>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <x-form.field label="Kecamatan" name="kecamatan_id" :required="true">
                                        <x-form.select name="kecamatan_id" wire:model.live="kecamatan_id">
                                            <option value="">— pilih kecamatan —</option>
                                            @foreach($kecamatanModal as $kec)
                                                <option value="{{ $kec->id }}">Kec. {{ $kec->nama_kecamatan }}</option>
                                            @endforeach
                                        </x-form.select>
                                    </x-form.field>
                                    <x-form.field label="Desa / Kelurahan" name="desa_kelurahan_id">
                                        <x-form.select name="desa_kelurahan_id" wire:model="desa_kelurahan_id">
                                            <option value="">— tingkat kecamatan —</option>
                                            @foreach($desaModal as $desaOpsional)
                                                <option value="{{ $desaOpsional->id }}">
                                                    {{ $desaOpsional->nama_desa_kelurahan }}@if($desaModalInduk !== '' && $desaOpsional->kecamatan_id !== $desaModalInduk) (di luar kecamatan terpilih)@endif
                                                </option>
                                            @endforeach
                                        </x-form.select>
                                    </x-form.field>
                                </div>

                                <x-form.field label="Alamat Domisili" name="alamat_domisili">
                                    <x-form.textarea name="alamat_domisili" wire:model="alamat_domisili" :rows="2" placeholder="Minimal 10 karakter, Kosongkan untuk menghapus" />
                                </x-form.field>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <x-form.field label="Nomor Telepon" name="nomor_telepon">
                                        <x-form.input type="text" name="nomor_telepon" wire:model="nomor_telepon" placeholder="Contoh: 081234567890" icon="phone" />
                                    </x-form.field>
                                    <x-form.field label="Email" name="email">
                                        <x-form.input type="email" name="email" wire:model="email" placeholder="Contoh: duta@kormibdg.id" icon="mail" />
                                    </x-form.field>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <x-form.field label="Instagram" name="akun_instagram">
                                        <div class="relative">
                                            <span class="absolute inset-y-0 left-0 flex items-center pl-3.5 text-slate-400 font-bold text-xs">@</span>
                                            <input
                                                type="text"
                                                id="akun_instagram"
                                                name="akun_instagram"
                                                wire:model="akun_instagram"
                                                placeholder="username_instagram"
                                                class="w-full pl-8 pr-4 py-2.5 bg-slate-50 border {{ $errors->has('akun_instagram') ? 'border-rose-400 ring-2 ring-rose-400/20' : 'border-slate-200 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-600/15' }} text-slate-800 rounded-xl text-xs font-semibold focus:bg-white focus:outline-none transition-all"
                                            >
                                        </div>
                                    </x-form.field>
                                    <div></div>
                                </div>
                            </div>

                            <div class="lg:col-span-5 space-y-4">
                                <x-form.image-upload
                                    :upload="$uploadFotoDuta"
                                    :savedPath="$foto_url"
                                    name="uploadFotoDuta"
                                    inputId="uploadFotoDutaWilayah"
                                    accept="image/jpeg,image/png,image/webp"
                                    emptyTitle="Pilih Pas Foto Duta"
                                    emptySubtitle="Format JPG, PNG, WEBP — otomatis dikompres ≤ 1 MB"
                                    aspectRatio="h-52 sm:h-60"
                                />

                                <x-form.field label="Kategori Duta" name="kategori_duta" :required="true">
                                    <x-form.select name="kategori_duta" wire:model="kategori_duta">
                                        @foreach($kategoriModal as $kategori)
                                            <option value="{{ $kategori }}">{{ $kategori }}</option>
                                        @endforeach
                                    </x-form.select>
                                </x-form.field>

                                <x-form.field label="Tahun Pemilihan" name="tahun_pemilihan" :required="true">
                                    <x-form.input type="number" name="tahun_pemilihan" wire:model="tahun_pemilihan" :min="2020" :max="2034" icon="calendar-days" />
                                </x-form.field>

                                <x-form.field label="Gelar / Prestasi" name="gelar_prestasi">
                                    <x-form.input name="gelar_prestasi" wire:model="gelar_prestasi" placeholder="Contoh: Juara 1 Senam Bugar Jabar 2025" icon="award" />
                                </x-form.field>

                                <x-form.field label="Deskripsi Prestasi" name="deskripsi_prestasi">
                                    <x-form.textarea name="deskripsi_prestasi" wire:model="deskripsi_prestasi" :rows="3" placeholder="Jejak kejuaraan, sertifikasi, atau peran penggerak di masyarakat" />
                                </x-form.field>

                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 lg:grid-cols-1">
                                    <x-form.field label="Bank" name="nama_bank">
                                        <x-form.select name="nama_bank" wire:model="nama_bank">
                                            <option value="">— belum diisi —</option>
                                            @foreach($bankModal as $bank)
                                                <option value="{{ $bank }}">{{ $bank }}</option>
                                            @endforeach
                                        </x-form.select>
                                    </x-form.field>
                                    <x-form.field label="Nomor Rekening" name="nomor_rekening">
                                        {{-- type=text + inputmode numeric: nomor berawal nol hilang kalau input angka. --}}
                                        <x-form.input
                                            type="text"
                                            name="nomor_rekening"
                                            wire:model="nomor_rekening"
                                            placeholder="Contoh: 0012345678"
                                            icon="credit-card"
                                            inputmode="numeric"
                                            maxlength="25"
                                        />
                                    </x-form.field>
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-3 pt-2 border-t border-slate-100">
                            <p class="text-[11px] text-slate-400 font-semibold">
                                Status keaktifan, unggulan, dan persetujuan pendaftaran tetap diubah dari halaman Duta Olahraga.
                            </p>
                            <div class="flex items-center gap-3">
                                <x-ui.button variant="outline" size="default" wire:click="tutupFormProfil">
                                    Batal
                                </x-ui.button>
                                <x-ui.button variant="emerald" size="default" icon="check" type="submit" loading-target="simpanProfil">
                                    Simpan Profil
                                </x-ui.button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
    @else
    <!-- Tabel Wilayah -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs sm:text-sm">
                <thead class="bg-slate-50 border-b border-slate-100 text-slate-500 text-[11px] uppercase tracking-wider">
                    <tr>
                        <th class="p-4">
                            <button type="button" wire:click="urutkan('nama')" class="inline-flex items-center gap-1 font-bold uppercase tracking-wider hover:text-emerald-700 transition cursor-pointer">
                                {{ $tab === 'kecamatan' ? 'Kecamatan' : 'Desa / Kelurahan' }}
                                @if($urut === 'nama')
                                    <i data-lucide="{{ $arah === 'asc' ? 'arrow-up' : 'arrow-down' }}" class="w-3.5 h-3.5"></i>
                                @else
                                    <i data-lucide="chevrons-up-down" class="w-3.5 h-3.5 opacity-40"></i>
                                @endif
                            </button>
                        </th>
                        @if($tab === 'kecamatan')
                            <th class="p-4">Desa Terisi</th>
                        @else
                            <th class="p-4">Kecamatan</th>
                            {{-- Selaras dengan kolom keempat berkas Excel level desa. --}}
                            <th class="p-4">Duta Olahraga</th>
                        @endif
                        <th class="p-4 text-center">
                            <button type="button" wire:click="urutkan('total')" class="inline-flex items-center gap-1 font-bold uppercase tracking-wider hover:text-emerald-700 transition cursor-pointer">
                                Jumlah Isian
                                @if($urut === 'total')
                                    <i data-lucide="{{ $arah === 'asc' ? 'arrow-up' : 'arrow-down' }}" class="w-3.5 h-3.5"></i>
                                @else
                                    <i data-lucide="chevrons-up-down" class="w-3.5 h-3.5 opacity-40"></i>
                                @endif
                            </button>
                        </th>
                        <th class="p-4 whitespace-nowrap">Terakhir Isian</th>
                        <th class="p-4 text-center">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($baris as $item)
                        @php
                            $indukBuka = $tab === 'kecamatan'
                                ? ($kecamatanAktif && $kecamatanAktif['id'] === $item['id'])
                                : ($desaAktif && $desaAktif['id'] === $item['id']);
                        @endphp
                        <tr wire:key="{{ $tab }}-{{ $item['id'] }}"
                            class="transition-colors {{ $item['total'] === 0 ? 'bg-rose-50/70 hover:bg-rose-50' : ($indukBuka ? 'bg-emerald-50/60' : 'hover:bg-slate-50/60') }}">
                            <td class="p-4">
                                <div class="flex items-center gap-1.5">
                                    <button type="button"
                                        wire:click="{{ $tab === 'kecamatan' ? 'bukaKecamatan' : 'bukaDesa' }}('{{ $item['id'] }}')"
                                        aria-expanded="{{ $indukBuka ? 'true' : 'false' }}"
                                        title="{{ $indukBuka ? 'Tutup rincian' : 'Lihat rincian' }} {{ $tab === 'kecamatan' ? 'daftar desa/kelurahan' : 'daftar isian survei' }}"
                                        class="shrink-0 w-7 h-7 inline-flex items-center justify-center rounded-lg border transition cursor-pointer {{ $indukBuka ? 'bg-emerald-600 border-emerald-600 text-white' : 'bg-white border-slate-200 text-slate-500 hover:border-emerald-300 hover:text-emerald-700' }}">
                                        <i data-lucide="{{ $indukBuka ? 'chevron-down' : 'chevron-right' }}" class="w-3.5 h-3.5"></i>
                                    </button>
                                    <span class="font-extrabold {{ $item['total'] === 0 ? 'text-rose-700' : 'text-slate-900' }}">
                                        {{ $tab === 'kecamatan' ? 'Kec. ' : '' }}{{ $item['nama'] }}
                                    </span>
                                </div>
                            </td>
                            <td class="p-4">
                                @if($tab === 'kecamatan')
                                    <span class="font-bold text-slate-700">{{ $item['desa_terisi'] }}/{{ $item['jumlah_desa'] }}</span>
                                    <span class="text-[11px] text-slate-400">desa</span>
                                    <span class="mt-1 block h-1 w-24 rounded-full bg-slate-100 overflow-hidden">
                                        <span class="block h-full rounded-full {{ $item['desa_terisi'] === 0 ? 'bg-rose-300' : 'bg-emerald-400' }}"
                                              style="width: {{ $item['jumlah_desa'] > 0 ? round($item['desa_terisi'] / $item['jumlah_desa'] * 100) : 0 }}%"></span>
                                    </span>
                                @else
                                    <span class="text-slate-600 font-semibold">{{ $item['wilayah'] ? 'Kec. ' . $item['wilayah'] : '-' }}</span>
                                @endif
                            </td>
                            @if($tab === 'desa')
                                <td class="p-4">
                                    @include('livewire.backend.kormi.apmo.partials.sel-duta', ['duta' => $item['duta'] ?? []])
                                </td>
                            @endif
                            <td class="p-4 text-center">
                                <span class="inline-flex min-w-[2rem] justify-center px-2.5 py-1 rounded-xl font-black {{ $item['total'] === 0 ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-800' }}">
                                    {{ number_format($item['total']) }}
                                </span>
                            </td>
                            <td class="p-4 whitespace-nowrap text-slate-500 text-xs">
                                {{ $item['terakhir'] ?? '—' }}
                            </td>
                            <td class="p-4 text-center">
                                <x-ui.badge :variant="$item['total'] === 0 ? 'rose' : 'emerald'" :dot="true" size="sm">
                                    {{ $item['total'] === 0 ? 'Belum input' : 'Sudah input' }}
                                </x-ui.badge>
                            </td>
                        </tr>

                        @if($indukBuka && $tab === 'kecamatan')
                            {{-- Level 2: daftar desa/kelurahan milik kecamatan ini --}}
                            <tr wire:key="{{ $tab }}-{{ $item['id'] }}-rincian">
                                <td colspan="5" class="p-0 bg-slate-50/80 border-y border-slate-200/70">
                                    <div class="pl-6 sm:pl-10 pr-3 sm:pr-5 py-4 border-l-2 border-emerald-400/70">
                                        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                                            <p class="text-[11px] font-black uppercase tracking-wider text-slate-500">
                                                <i data-lucide="map" class="w-3.5 h-3.5 inline-block mr-1 text-emerald-600"></i>
                                                Desa/kelurahan di Kecamatan {{ $item['nama'] }}
                                                <span class="ml-1 font-bold normal-case tracking-normal text-slate-400">
                                                    ({{ number_format($item['desa_terisi']) }} dari {{ number_format($item['jumlah_desa']) }} sudah mengirim isian)
                                                </span>
                                            </p>
                                            @if($urlEksporDesa)
                                                <x-ui.button :href="$urlEksporDesa"
                                                    variant="outline" size="sm" icon="file-spreadsheet">
                                                    Ekspor daftar desa
                                                </x-ui.button>
                                            @endif
                                        </div>

                                        @if($desaBuka === [])
                                            <p class="text-xs text-slate-500 py-2">
                                                Data master desa/kelurahan untuk kecamatan ini belum tersedia.
                                            </p>
                                        @else
                                            <div class="bg-white rounded-xl border border-slate-200/80 overflow-hidden">
                                                <div class="overflow-x-auto">
                                                    <table class="w-full text-left text-xs">
                                                        <thead class="bg-slate-50/80 text-slate-500 text-[10px] uppercase tracking-wider">
                                                            <tr>
                                                                <th class="px-3 py-2.5 font-bold">Desa / Kelurahan</th>
                                                                <th class="px-3 py-2.5 font-bold">Duta Olahraga</th>
                                                                <th class="px-3 py-2.5 font-bold text-center">Jumlah Isian</th>
                                                                <th class="px-3 py-2.5 font-bold whitespace-nowrap">Terakhir Isian</th>
                                                                <th class="px-3 py-2.5 font-bold text-center">Status</th>
                                                                <th class="px-3 py-2.5 font-bold text-right">Rincian</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="divide-y divide-slate-100">
                                                            @foreach($desaBuka as $barisDesa)
                                                                @php $desaIniBuka = $desaAktif && $desaAktif['id'] === $barisDesa['id']; @endphp
                                                                <tr wire:key="desa-{{ $barisDesa['id'] }}"
                                                                    class="{{ $desaIniBuka ? 'bg-emerald-50/70' : 'hover:bg-slate-50/70' }}">
                                                                    <td class="px-3 py-2.5">
                                                                        <div class="flex items-center gap-1.5">
                                                                            <button type="button" wire:click="bukaDesa('{{ $barisDesa['id'] }}')"
                                                                                aria-expanded="{{ $desaIniBuka ? 'true' : 'false' }}"
                                                                                title="{{ $desaIniBuka ? 'Tutup daftar isian' : 'Lihat daftar isian survei' }}"
                                                                                class="shrink-0 w-6 h-6 inline-flex items-center justify-center rounded-lg border transition cursor-pointer {{ $desaIniBuka ? 'bg-emerald-600 border-emerald-600 text-white' : 'bg-white border-slate-200 text-slate-500 hover:border-emerald-300 hover:text-emerald-700' }}">
                                                                                <i data-lucide="{{ $desaIniBuka ? 'chevron-down' : 'chevron-right' }}" class="w-3 h-3"></i>
                                                                            </button>
                                                                            <span class="font-bold {{ $barisDesa['total'] === 0 ? 'text-rose-700' : 'text-slate-800' }}">
                                                                                {{ $barisDesa['nama'] }}
                                                                            </span>
                                                                            @if(\App\Support\KolomLaporanApmo::labelJenis($barisDesa['jenis'] ?? null, $barisDesa['nama']) === 'Kelurahan')
                                                                                <span class="px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 text-[9px] font-bold uppercase tracking-wide">Kelurahan</span>
                                                                            @endif
                                                                        </div>
                                                                    </td>
                                                                    <td class="px-3 py-2.5">
                                                                        @include('livewire.backend.kormi.apmo.partials.sel-duta', ['duta' => $barisDesa['duta'] ?? []])
                                                                    </td>
                                                                    <td class="px-3 py-2.5 text-center">
                                                                        <span class="inline-flex min-w-[1.75rem] justify-center px-2 py-0.5 rounded-lg font-black {{ $barisDesa['total'] === 0 ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-700' }}">
                                                                            {{ number_format($barisDesa['total']) }}
                                                                        </span>
                                                                    </td>
                                                                    <td class="px-3 py-2.5 whitespace-nowrap text-slate-500">{{ $barisDesa['terakhir'] ?? '—' }}</td>
                                                                    <td class="px-3 py-2.5 text-center">
                                                                        <x-ui.badge :variant="$barisDesa['total'] === 0 ? 'rose' : 'emerald'" :dot="true" size="sm">
                                                                            {{ $barisDesa['total'] === 0 ? 'Belum input' : 'Sudah input' }}
                                                                        </x-ui.badge>
                                                                    </td>
                                                                    <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                                                        <button type="button" wire:click="bukaDesa('{{ $barisDesa['id'] }}')"
                                                                            class="inline-flex items-center gap-1 font-bold text-slate-500 hover:text-emerald-700 transition cursor-pointer">
                                                                            <i data-lucide="{{ $desaIniBuka ? 'list-x' : 'list-checks' }}" class="w-3.5 h-3.5"></i>
                                                                            {{ $desaIniBuka ? 'Tutup isian' : 'Lihat isian' }}
                                                                        </button>
                                                                    </td>
                                                                </tr>

                                                                @if($desaIniBuka)
                                                                    {{-- Level 3: daftar isian survei desa ini --}}
                                                                    <tr wire:key="isian-{{ $barisDesa['id'] }}">
                                                                        <td colspan="6" class="p-0 bg-slate-50/60">
                                                                            @include('livewire.backend.kormi.apmo.partials.rekap-isian', [
                                                                                'desa' => $barisDesa,
                                                                                'isian' => $isian,
                                                                                'kolomIsian' => $kolomIsian,
                                                                            ])
                                                                        </td>
                                                                    </tr>
                                                                @endif
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @elseif($indukBuka && $tab === 'desa')
                            {{-- Tab desa: satu level lebih dalam, langsung daftar isian --}}
                            <tr wire:key="{{ $tab }}-{{ $item['id'] }}-isian">
                                {{-- Tab desa punya 6 kolom (Desa, Kecamatan, Duta, Jumlah, Terakhir, Status). --}}
                                <td colspan="6" class="p-0 bg-slate-50/80 border-y border-slate-200/70">
                                    <div class="pl-6 sm:pl-10 pr-3 sm:pr-5 py-4 border-l-2 border-emerald-400/70">
                                        @include('livewire.backend.kormi.apmo.partials.rekap-isian', [
                                            'desa' => $item,
                                            'isian' => $isian,
                                            'kolomIsian' => $kolomIsian,
                                        ])
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="{{ $tab === 'kecamatan' ? 5 : 6 }}" class="p-10 text-center">
                                <i data-lucide="inbox" class="w-8 h-8 mx-auto text-slate-300"></i>
                                <p class="mt-2 text-sm font-bold text-slate-600">Tidak ada wilayah yang cocok</p>
                                <p class="text-xs text-slate-400 mt-0.5">
                                    @if(trim($cari) !== '')
                                        Ubah kata kunci pencarian atau kosongkan kolom cari.
                                    @else
                                        Data master {{ $tab === 'kecamatan' ? 'kecamatan' : 'desa/kelurahan' }} belum tersedia.
                                    @endif
                                </p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 py-3 border-t border-slate-100 bg-slate-50/60 text-[11px] font-semibold text-slate-500">
            {{ number_format(count($baris)) }} {{ $tab === 'kecamatan' ? 'kecamatan' : 'desa/kelurahan' }} ditampilkan ·
            Klik judul kolom "{{ $tab === 'kecamatan' ? 'Kecamatan' : 'Desa / Kelurahan' }}" atau "Jumlah Isian" untuk mengurutkan ·
            Tanda panah pada baris membuka rinciannya · setiap tabel memiliki tombol "Ekspor Excel".
        </div>
    </div>
    @endif
</div>
