@php
    // Plafon yang dipakai penjaga ukuran di bawah dibaca dari aturan staging Livewire,
    // bukan angka tetap: properti maxSizeMB sebelumnya keras 10 MB dan tidak pernah
    // digunakan, sehingga salinan "Maksimal 50 MB" di menu tidak punya padanan nyata.
    $plafonStagingMB = \App\Support\PenolakanUnggahanStaging::plafonMB();
@endphp

@props([
    'upload' => null,
    'savedPath' => null,
    'name' => 'uploadBerkas',
    'inputId' => 'fileDropzoneInput_' . rand(1000, 9999),
    'accept' => '.pdf,.doc,.docx,.xls,.xlsx,.pptx,.zip',
    'maxSizeMB' => $plafonStagingMB,
    'title' => 'Unggah Dokumen Berkas',
    'subtitle' => 'PDF, DOC, DOCX, XLS, XLSX, PPTX, ZIP (Maksimal '.$plafonStagingMB.' MB)',
])

<div 
    x-data="{
        isDragging: false,
        penolakanUkuran: null,
        plafonByte: {{ max((int) $maxSizeMB, 0) }} * 1024 * 1024,
        handleFiles(files, input) {
            if (!files || files.length === 0) return;
            const file = files[0];
            this.penolakanUkuran = null;

            // Berkas di atas plafon tidak dikirim sama sekali. Menolaknya setelah seluruh
            // byte masuk ke endpoint staging hanya menghasilkan pesan galat jauh di belakang
            // (dan memakai ruang disk container untuk berkas yang pasti dibuang).
            if (this.plafonByte > 0 && file.size > this.plafonByte) {
                const mb = (file.size / 1024 / 1024).toFixed(1).replace('.', ',');
                this.penolakanUkuran = 'Ukuran berkas ' + mb + ' MB, melewati batas '
                    + {{ max((int) $maxSizeMB, 0) }} + ' MB. Berkas tidak dikirim.';
                this.isDragging = false;
                if (input) input.value = '';
                return;
            }

            @this.upload('{{ $name }}', file, 
                () => { this.isDragging = false; }, 
                () => { this.isDragging = false; }
            );
        }
    }"
    class="space-y-2.5 w-full"
>
    <!-- Dropzone Box for Generic Files -->
    <div 
        @dragover.prevent="isDragging = true"
        @dragleave.prevent="isDragging = false"
        @drop.prevent="isDragging = false; handleFiles($event.dataTransfer.files, $refs.genericFileInput)"
        @click="$refs.genericFileInput.click()"
        class="w-full p-4 sm:p-5 rounded-xl sm:rounded-2xl border-2 border-dashed transition-all duration-200 relative flex flex-col items-center justify-center cursor-pointer group select-none text-center"
        :class="isDragging ? 'border-emerald-500 bg-emerald-50/70 scale-[0.99] ring-4 ring-emerald-500/10' : '{{ $upload ? 'border-emerald-500 bg-emerald-50/20' : 'border-slate-200/90 bg-slate-50/60 hover:bg-slate-100/70 hover:border-emerald-400/80' }}'"
    >
        @if($upload)
            <div class="w-10 h-10 rounded-xl bg-emerald-500 text-white flex items-center justify-center mx-auto mb-2 shadow-sm">
                <i data-lucide="file-check" class="w-5 h-5"></i>
            </div>
            @php
                // Nama dan ukuran dibaca lewat helper yang sama seperti x-form.image-upload:
                // panggilan langsung pada properti yang isinya string (snapshot basi setelah
                // berkas staging dibersihkan) melempar "Call to a member function ... on string"
                // dan menjatuhkan seluruh halaman formulir. Percabangan ditulis multi-baris
                // karena direktif yang menempel teks tidak ikut dikompilasi Livewire.
                $namaBerkas = \App\Support\PratinjauUnggahan::nama($upload);
                $ukuranBerkas = \App\Support\PratinjauUnggahan::ukuran($upload);
            @endphp
            <p class="text-xs font-black text-emerald-950 truncate max-w-full px-2">{{ $namaBerkas }}</p>
            <p class="text-[10px] text-emerald-700 mt-0.5 font-bold">
                &#10003;
                @if($ukuranBerkas)
                    {{ $ukuranBerkas }} Siap Diunggah
                @else
                    Berkas Siap Diunggah
                @endif
            </p>
        @elseif($savedPath)
            <div class="w-10 h-10 rounded-xl bg-slate-900 text-white flex items-center justify-center mx-auto mb-2 shadow-sm">
                <i data-lucide="file-text" class="w-5 h-5 text-emerald-400"></i>
            </div>
            <p class="text-xs font-black text-slate-800 truncate max-w-full px-2">{{ basename($savedPath) }}</p>
            <p class="text-[10px] text-slate-400 mt-0.5">Berkas Tersimpan di Server</p>
        @else
            <div class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-emerald-600 flex items-center justify-center mx-auto mb-2 shadow-2xs group-hover:scale-110 transition-transform">
                <i data-lucide="folder-up" class="w-4.5 h-4.5"></i>
            </div>
            <p class="text-xs font-bold text-slate-700 group-hover:text-emerald-700 transition-colors">{{ $title }}</p>
            <p class="text-[10px] text-slate-400 mt-0.5">{{ $subtitle }}</p>
        @endif
    </div>

    <!-- Hidden Native File Input -->
    <input 
        x-ref="genericFileInput" 
        id="{{ $inputId }}" 
        type="file" 
        accept="{{ $accept }}" 
        @change="handleFiles($event.target.files, $event.target)"
        class="hidden"
    >

    @if($upload)
        <div class="flex items-center justify-end px-1">
            <button 
                type="button" 
                wire:click="$set('{{ $name }}', null)" 
                class="text-[11px] text-rose-600 hover:text-rose-800 font-bold hover:underline cursor-pointer"
            >
                Hapus Berkas
            </button>
        </div>
    @endif

    {{-- Penolakan ukuran dihitung di browser, jadi tidak lewat error bag Livewire:
         elemennya selalu dirender lalu ditampilkan dengan x-show agar ikon lucide sempat
         diganti dan pesan tidak hilang saat komponen di-morph. --}}
    <div
        x-show="penolakanUkuran"
        x-transition.opacity
        class="text-xs text-rose-600 font-bold flex items-center gap-1"
        style="display: none;"
    >
        <i data-lucide="alert-circle" class="w-3.5 h-3.5"></i>
        <span x-text="penolakanUkuran"></span>
    </div>

    @error($name)
        <span class="text-xs text-rose-600 block font-bold flex items-center gap-1">
            <i data-lucide="alert-circle" class="w-3.5 h-3.5"></i>
            <span>{{ $message }}</span>
        </span>
    @enderror
</div>
