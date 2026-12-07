@php
    $jumlahIsian = (int) ($isian['total'] ?? 0);
    $barisIsian = $isian['baris'] ?? [];
    $sisa = max(0, $jumlahIsian - count($barisIsian));
@endphp

<div class="py-3">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
        <p class="text-[11px] font-black uppercase tracking-wider text-slate-500">
            <i data-lucide="clipboard-list" class="w-3.5 h-3.5 inline-block mr-1 text-emerald-600"></i>
            Daftar isian survei
            <span class="ml-1 font-bold normal-case tracking-normal text-slate-400">
                {{ $desa['nama'] }} · Kecamatan {{ $desa['wilayah'] ?: '—' }} ·
                {{ number_format($jumlahIsian) }} isian
            </span>
        </p>

        @if($jumlahIsian > 0 && ! empty($desa['url_isian']))
            {{-- Binding mentah: hindari escape ganda "&" -> "&amp;amp;" di dalam komponen button. --}}
            <x-ui.button
                :href="$desa['url_isian']"
                variant="outline"
                size="sm"
                icon="file-spreadsheet"
                title="Unduh seluruh daftar isian survei desa ini ke Excel"
            >
                Ekspor daftar isian
            </x-ui.button>
        @endif
    </div>

    @if($jumlahIsian === 0)
        <div class="bg-white rounded-xl border border-rose-200/70 px-4 py-5 text-center">
            <i data-lucide="inbox" class="w-6 h-6 mx-auto text-rose-300"></i>
            <p class="mt-1.5 text-xs font-bold text-rose-700">Belum ada isian survei dari desa/kelurahan ini</p>
            <p class="text-[11px] text-slate-500 mt-0.5">
                Angka pada tabel di atas juga masih 0, jadi belum ada jawaban angket yang tercatat untuk wilayah ini.
            </p>
        </div>
    @else
        <div class="bg-white rounded-xl border border-slate-200/80 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-[11px] sm:text-xs">
                    <thead class="bg-slate-50/80 text-slate-500 text-[10px] uppercase tracking-wider">
                        <tr>
                            <th class="px-2.5 py-2 font-bold text-center w-8">#</th>
                            @foreach($kolomIsian as $kolom)
                                <th class="px-2.5 py-2 font-bold whitespace-nowrap" title="{{ $kolom['label'] }}">
                                    {{ $kolom['label'] }}
                                </th>
                            @endforeach
                            <th class="px-2.5 py-2 font-bold whitespace-nowrap text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($barisIsian as $nomor => $baris)
                            <tr wire:key="isian-{{ $desa['id'] }}-{{ $nomor }}" class="hover:bg-slate-50/70">
                                <td class="px-2.5 py-2 text-center text-slate-400 font-bold tabular-nums">
                                    {{ $nomor + 1 }}
                                </td>
                                @foreach($kolomIsian as $kolom)
                                    <td class="px-2.5 py-2 {{ in_array($kolom['tipe'], ['angka', 'tanggal'], true) ? 'whitespace-nowrap tabular-nums' : '' }}
                                        {{ $kolom['kunci'] === 'nama_lengkap' ? 'font-bold text-slate-800' : 'text-slate-600' }}">
                                        {{ \App\Support\KolomLaporanApmo::tampil($kolom['kunci'], $baris[$kolom['kunci']] ?? null) }}
                                    </td>
                                @endforeach
                                <td class="px-2.5 py-2 text-right whitespace-nowrap">
                                    {{-- Binding mentah: hindari escape ganda "&" bila URL berisi query string. --}}
                                    <x-ui.button
                                        :href="route('admin.apmo.wilayah.isian.pdf', $baris['id'])"
                                        variant="outline"
                                        size="sm"
                                        icon="file-down"
                                        title="Unduh PDF isian {{ $baris['nama_lengkap'] }}"
                                    >
                                        PDF
                                    </x-ui.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5 border-t border-slate-100 bg-slate-50/60 text-[11px] font-semibold text-slate-500">
                <span>
                    Menampilkan {{ number_format(count($barisIsian)) }} dari {{ number_format($jumlahIsian) }} isian
                    @if($sisa > 0)
                        · {{ number_format($sisa) }} isian berikutnya belum dimuat
                    @endif
                </span>

                @if($sisa > 0)
                    <button type="button" wire:click="muatIsianBerikut" wire:loading.attr="disabled"
                        class="inline-flex items-center gap-1 font-bold text-emerald-700 hover:text-emerald-800 transition cursor-pointer disabled:opacity-50">
                        <i data-lucide="chevrons-down" class="w-3.5 h-3.5"></i>
                        Muat {{ number_format(min($sisa, \App\Services\RekapSurveiApmoWilayah::BATAS_ISIAN)) }} isian lagi
                    </button>
                @endif
            </div>
        </div>
    @endif
</div>
