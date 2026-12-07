@php
    // Satu sumber rendering sel Duta Olahraga untuk tabel tab desa dan blok accordion
    // kecamatan: 0 nama = tanda kosong netral, 1 nama = teks biasa, 2+ = maksimal dua nama
    // bertumpuk dengan sisa jumlahnya sebagai lencana "+N". Teks kosong (bukan "—") hanya
    // dipakai pada berkas Excel, bukan di layar.
    $dutaSel = is_array($duta ?? null) ? $duta : [];
@endphp

@if($dutaSel === [])
    <span class="italic text-slate-400" title="Belum ada Duta Olahraga aktif">&mdash;</span>
@elseif(count($dutaSel) === 1)
    <span class="text-slate-700">{{ $dutaSel[0] }}</span>
@else
    @php
        $dutaUtama = array_slice($dutaSel, 0, 2);
        $dutaSisa = array_slice($dutaSel, 2);
    @endphp
    <div class="flex flex-col gap-0.5 text-[11px] leading-tight text-slate-600">
        @foreach($dutaUtama as $namaDuta)
            <span>{{ $namaDuta }}</span>
        @endforeach
        @if($dutaSisa !== [])
            <span class="inline-flex w-fit items-center rounded-md bg-slate-100 px-1.5 py-0.5 font-bold text-slate-500"
                  title="Duta lainnya: {{ implode(', ', $dutaSisa) }}">+{{ count($dutaSisa) }}</span>
        @endif
    </div>
@endif
