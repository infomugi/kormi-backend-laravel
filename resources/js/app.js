import '../css/app.css';
import './bootstrap';
import { createIcons, icons } from 'lucide';
import flatpickr from 'flatpickr';
import { Indonesian } from 'flatpickr/dist/l10n/id.js';
import { compressImageClientSide } from './image-compressor';
import { markdownToHtml, htmlToMarkdown, teksKeParagraf } from './markdown-converter';
import { daftarkanAbsensiKamera } from './absensi-kamera';

window.flatpickr = flatpickr;
flatpickr.localize(Indonesian);
window.compressImageClientSide = compressImageClientSide;
window.markdownToHtml = markdownToHtml;
window.htmlToMarkdown = htmlToMarkdown;
daftarkanAbsensiKamera();

// ---------- Kompresi otomatis input gambar ber-wire:model ----------
// Input gambar polos (tanpa komponen image-upload) diintersepsi di fase capture,
// dikompres berurutan, lalu event `change` di-dispatch ulang agar Livewire
// menjalankan unggahan seperti biasa (spinner & temporaryUrl tetap bekerja).
function pasangKompresiUnggahGambar() {
    if (window.__kdKompresTerpasang) {
        return;
    }
    window.__kdKompresTerpasang = true;

    const adalahInputGambarWire = (el) => {
        if (! (el instanceof HTMLInputElement) || el.type !== 'file') {
            return false;
        }
        if (! el.files || el.files.length === 0) {
            return false;
        }
        const accept = (el.getAttribute('accept') || '').toLowerCase();
        if (! accept.includes('image/')) {
            return false;
        }
        return ['wire:model', 'wire:model.live', 'wire:model.blur', 'wire:model.change', 'wire:model.lazy']
            .some((nama) => el.hasAttribute(nama));
    };

    let chip = null;
    let aktif = 0;
    let timerSembunyi = null;

    const pastikanChip = () => {
        if (! chip) {
            chip = document.createElement('div');
            chip.className = 'kd-kompres-indikator';
            chip.setAttribute('role', 'status');
            chip.setAttribute('aria-live', 'polite');
            document.body.appendChild(chip);
        }
        return chip;
    };

    const tampilkanChip = (teks) => {
        clearTimeout(timerSembunyi);
        const el = pastikanChip();
        el.textContent = teks;
        el.classList.add('is-aktif');
    };

    const sembunyikanChip = () => {
        if (chip) {
            chip.classList.remove('is-aktif');
        }
    };

    const kompres = async (berkas) => {
        if (! window.compressImageClientSide) {
            return berkas;
        }
        try {
            const hasil = await window.compressImageClientSide(berkas, {
                maxSizeMB: 1,
                maxWidthOrHeight: 1600,
                initialQuality: 0.85,
            });
            return hasil || berkas;
        } catch (e) {
            return berkas;
        }
    };

    document.addEventListener('change', async (event) => {
        const input = event.target;
        if (! input || event.__kompresiSelesai) {
            return;
        }
        if (! adalahInputGambarWire(input)) {
            return;
        }

        // Cegah listener Livewire di fase target berjalan sebelum kompresi selesai.
        event.stopPropagation();

        const asli = Array.from(input.files);
        const adaHeic = asli.some((berkas) =>
            /^image\/hei[cf]/i.test(berkas.type || '') || /\.(heic|heif)$/i.test(berkas.name || '')
        );
        const labelKompres = adaHeic ? 'Mengonversi/mengompres foto' : 'Mengompres foto';
        aktif += 1;
        tampilkanChip(asli.length > 1 ? labelKompres + ' 1/' + asli.length + '…' : labelKompres + '…');

        try {
            const hasil = [];
            for (let i = 0; i < asli.length; i++) {
                if (asli.length > 1) {
                    tampilkanChip(labelKompres + ' ' + (i + 1) + '/' + asli.length + '…');
                }
                let berkas = asli[i];
                if ((berkas.type || '').startsWith('image/')) {
                    berkas = await kompres(berkas);
                }
                hasil.push(berkas);
            }

            if (typeof DataTransfer !== 'undefined') {
                const dt = new DataTransfer();
                hasil.forEach((berkas) => dt.items.add(berkas));
                input.files = dt.files;
            }
        } catch (e) {
            // Bila penyalinan gagal, biarkan berkas asli pada input.
        } finally {
            // Dispatch ulang bertanda agar Livewire menerima event & tidak dikompres dua kali.
            const ulang = new Event('change', { bubbles: true });
            ulang.__kompresiSelesai = true;
            input.dispatchEvent(ulang);

            aktif = Math.max(0, aktif - 1);
            if (aktif === 0) {
                timerSembunyi = setTimeout(sembunyikanChip, 250);
            }
        }
    }, true);
}

pasangKompresiUnggahGambar();

/**
 * Elemen blok selain <div>. Sebuah <div> yang tidak memuatnya dianggap pemisah
 * baris buatan contenteditable, bukan struktur yang memang dibuat penulis.
 */
const POLA_BLOK_BERSARANG = 'p,h1,h2,h3,h4,h5,h6,ul,ol,blockquote,pre,table,figure,hr,img,iframe,section,article,aside,main';

function lepasKarakterTeksPenuh(teks) {
    return String(teks)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

/**
 * Ratakan keluaran contenteditable menjadi paragraf <p> standar berita.
 *
 * Enter pada kanvas WYSIWYG menghasilkan <div>baris</div> (Chrome/Safari) atau
 * <br> (Firefox). Keduanya tidak diberi jarak oleh CSS artikel, jadi naskah
 * yang diketik di mode Visual tampil sebagai satu blok padat di halaman publik.
 * Unsur BERATTRIBUT (callout, figure, tabel dari toolbar) dan blok lain disalin
 * utuh — hanya pemisah baris buatan editor yang diratakan.
 */
function ratakanParagrafNaskah(akar) {
    const blok = [];
    let tekun = '';

    const tutup = () => {
        const isi = tekun.replace(/^(?:\s|<br\s*\/?>)+/i, '').replace(/(?:\s|<br\s*\/?>)+$/i, '').trim();
        if (isi !== '') {
            blok.push(`<p>${isi}</p>`);
        }
        tekun = '';
    };

    const berjalan = (induk) => {
        Array.from(induk.childNodes).forEach((simpul) => {
            if (simpul.nodeType === Node.TEXT_NODE) {
                tekun += lepasKarakterTeksPenuh(simpul.textContent);
                return;
            }
            if (simpul.nodeType !== Node.ELEMENT_NODE) return;

            const tag = simpul.tagName.toLowerCase();

            if (tag === 'br') {
                tutup();
                return;
            }

            const pemisahBuatanEditor = tag === 'div'
                && simpul.attributes.length === 0
                && !simpul.querySelector(POLA_BLOK_BERSARANG);

            if (pemisahBuatanEditor) {
                tutup();
                berjalan(simpul);
                tutup();
                return;
            }

            tutup();
            blok.push(simpul.outerHTML);
        });
    };

    berjalan(akar);
    tutup();

    return blok.join('\n\n');
}

window.kormiEditor = function(initialContent = '') {
    return {
        isFullscreen: false,
        editorMode: 'html', // 'visual', 'html', 'md', 'view', 'split'
        fontSize: 'text-sm', // 'text-xs', 'text-sm', 'text-base', 'text-lg'
        searchWord: '',
        showFindReplace: false,
        replaceWord: '',
        notifPasteMd: false,
        notifMessage: '',
        isUploadingImage: false,
        content: initialContent,

        init() {
            // Enter di kanvas visual harus membuka paragraf, bukan baris tanpa
            // jarak. Didukung Chrome/Safari; Firefox tetap diratakan saat sync.
            try {
                document.execCommand('defaultParagraphSeparator', false, 'p');
            } catch (e) {
                // Browser tanpa execCommand: ratakanParagrafNaskah yang bekerja.
            }

            // Inisialisasi konten dari textarea jika ada
            const textareaEl = document.getElementById('textareaNaskahBerita');
            if (textareaEl && textareaEl.value) {
                this.content = textareaEl.value;
            }
        },

        /**
         * Livewire hanya boleh disentuh saat jeda (blur atau aksi toolbar).
         * Mengirim naskah tiap ketikan membuat komponen me-render ulang div yang
         * di sisi server berisi kosong, dan morphdom menghapus isi kanvas.
         */
        syncFromVisual(kirim = true) {
            const visualEl = document.getElementById('visualEditorContainer');
            const textareaEl = document.getElementById('textareaNaskahBerita');
            if (!visualEl) return;

            this.content = ratakanParagrafNaskah(visualEl);
            if (textareaEl) {
                textareaEl.value = this.content;
            }

            if (kirim) {
                if (textareaEl) {
                    textareaEl.dispatchEvent(new Event('input', { bubbles: true }));
                }
                return;
            }

            // Tanpa round-trip: properti server tetap ikut supaya simpan() tidak
            // kehilangan ketikan terakhir, tapi halaman tidak dirender ulang di
            // tengah mengetik.
            this.$wire.set('isi_konten', this.content, false);
        },

        syncToVisual() {
            const visualEl = document.getElementById('visualEditorContainer');
            const textareaEl = document.getElementById('textareaNaskahBerita');
            let currentVal = (textareaEl ? textareaEl.value : this.content) || this.content || '';

            if (typeof window.markdownToHtml === 'function') {
                const isRawMarkdown = /(^#{1,6}\s+|^\s*[-*+]\s+|^\s*\d+\.\s+|^\s*>\s+|\*\*|__|~~|\[.*?\]\(.*?\)|\|.*\|.*\|)/m.test(currentVal);
                if (isRawMarkdown) {
                    currentVal = window.markdownToHtml(currentVal);
                    this.content = currentVal;
                    if (textareaEl) {
                        textareaEl.value = currentVal;
                        textareaEl.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
            }

            if (visualEl) {
                // Sekadar tampilan: textarea tetap berisi naskah mentah, jadi
                // kolom database dan respons API tidak berubah karena melihat.
                visualEl.innerHTML = teksKeParagraf(currentVal) || '<p><br></p>';
            }
        },

        setMode(newMode) {
            const textareaEl = document.getElementById('textareaNaskahBerita');
            const oldMode = this.editorMode;

            // Jika berpindah DARI mode visual, sinkronkan perubahan HTML ke textarea & content
            if (oldMode === 'visual') {
                this.syncFromVisual();
            }

            let currentVal = (textareaEl ? textareaEl.value : this.content) || this.content || '';

            // 1. Berpindah DARI MD -> ke Mode HTML / Visual / View / Split
            if (oldMode === 'md' && (newMode === 'html' || newMode === 'visual' || newMode === 'view' || newMode === 'split')) {
                if (typeof window.markdownToHtml === 'function' && currentVal.trim()) {
                    currentVal = window.markdownToHtml(currentVal);
                    this.content = currentVal;
                    if (textareaEl) {
                        textareaEl.value = currentVal;
                        textareaEl.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
            }
            // 2. Berpindah DARI HTML/Visual -> ke Mode MD
            else if ((oldMode === 'html' || oldMode === 'visual' || oldMode === 'view' || oldMode === 'split') && newMode === 'md') {
                if (typeof window.htmlToMarkdown === 'function' && currentVal.trim()) {
                    currentVal = window.htmlToMarkdown(currentVal);
                    this.content = currentVal;
                    if (textareaEl) {
                        textareaEl.value = currentVal;
                        textareaEl.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
            }

            this.editorMode = newMode;

            // Jika berpindah KE mode visual, muat konten ke dalam visual container
            if (newMode === 'visual') {
                this.$nextTick(() => {
                    this.syncToVisual();
                });
                setTimeout(() => {
                    this.syncToVisual();
                }, 30);
            }
        },

        handlePaste(event) {
            const clipboardData = event.clipboardData || window.clipboardData;
            if (!clipboardData) return;
            
            const pastedText = clipboardData.getData('text');
            if (!pastedText) return;

            // Jika sedang dalam mode HTML, ubah markdown ke clean HTML secara otomatis
            if (this.editorMode === 'html' || this.editorMode === 'split') {
                const isMarkdown = /(^#{1,6}\s+|^\s*[-*+]\s+|^\s*\d+\.\s+|^\s*>\s+|\*\*|__|~~|\[.*?\]\(.*?\)|\|.*\|.*\|)/m.test(pastedText);

                if (isMarkdown && typeof window.markdownToHtml === 'function') {
                    event.preventDefault();
                    const cleanHtml = window.markdownToHtml(pastedText);
                    this.insertFormat('', '', cleanHtml);
                    
                    this.notifMessage = 'Teks Markdown berhasil dikonversi otomatis menjadi Clean HTML!';
                    this.notifPasteMd = true;
                    setTimeout(() => {
                        this.notifPasteMd = false;
                    }, 3500);
                }
            }
        },

        konversiKeHtmlBersih() {
            const el = document.getElementById('textareaNaskahBerita');
            if (!el || !el.value) return;
            if (typeof window.markdownToHtml === 'function') {
                el.value = window.markdownToHtml(el.value);
                el.dispatchEvent(new Event('input', { bubbles: true }));
                this.notifMessage = 'Naskah berhasil dibersihkan dan diformat menjadi Clean HTML!';
                this.notifPasteMd = true;
                setTimeout(() => {
                    this.notifPasteMd = false;
                }, 3000);
            }
        },

        toggleFullscreen() {
            this.isFullscreen = !this.isFullscreen;
            if (this.isFullscreen) {
                document.body.classList.add('overflow-hidden');
            } else {
                document.body.classList.remove('overflow-hidden');
            }
        },

        insertFormat(prefix, suffix = '', defaultText = '') {
            if (this.editorMode === 'visual') {
                const visualEl = document.getElementById('visualEditorContainer');
                if (visualEl) {
                    visualEl.focus();
                    if (prefix === '<strong>') {
                        document.execCommand('bold', false, null);
                    } else if (prefix === '<em>' || prefix === '*') {
                        document.execCommand('italic', false, null);
                    } else if (prefix === '<del>' || prefix === '~~') {
                        document.execCommand('strikeThrough', false, null);
                    } else if (prefix === '<mark>') {
                        const sel = window.getSelection();
                        if (sel && sel.rangeCount > 0) {
                            const range = sel.getRangeAt(0);
                            const selectedText = range.toString() || defaultText;
                            const markEl = document.createElement('mark');
                            markEl.className = 'bg-amber-200 px-1 py-0.5 rounded text-slate-900 font-semibold';
                            markEl.textContent = selectedText;
                            range.deleteContents();
                            range.insertNode(markEl);
                        }
                    } else {
                        const htmlToInsert = prefix + (window.getSelection()?.toString() || defaultText) + suffix;
                        document.execCommand('insertHTML', false, htmlToInsert);
                    }
                    this.syncFromVisual();
                }
                return;
            }

            const el = document.getElementById('textareaNaskahBerita');
            if (!el) return;
            const start = el.selectionStart;
            const end = el.selectionEnd;
            const text = el.value;
            const sel = text.substring(start, end) || defaultText;
            const replace = prefix + sel + suffix;
            
            el.focus();
            if (document.execCommand) {
                document.execCommand('insertText', false, replace);
            } else {
                el.value = text.substring(0, start) + replace + text.substring(end);
            }
            
            el.selectionStart = start + prefix.length;
            el.selectionEnd = start + prefix.length + sel.length;
            el.dispatchEvent(new Event('input', { bubbles: true }));
        },

        insertLineFormat(prefix, htmlTag = '') {
            if (this.editorMode === 'visual') {
                const visualEl = document.getElementById('visualEditorContainer');
                if (visualEl && htmlTag) {
                    visualEl.focus();
                    document.execCommand('formatBlock', false, `<${htmlTag}>`);
                    this.syncFromVisual();
                }
                return;
            }

            const el = document.getElementById('textareaNaskahBerita');
            if (!el) return;
            const start = el.selectionStart;
            const end = el.selectionEnd;
            const text = el.value;
            
            if (this.editorMode === 'html' && htmlTag) {
                const sel = text.substring(start, end) || 'Teks Judul';
                this.insertFormat(`<${htmlTag}>`, `</${htmlTag}>`, sel);
                return;
            }

            const prevNewline = text.lastIndexOf('\n', start - 1);
            const lineStart = prevNewline === -1 ? 0 : prevNewline + 1;
            
            const before = text.substring(0, lineStart);
            const currentLineAndRest = text.substring(lineStart);
            
            el.value = before + prefix + currentLineAndRest;
            el.focus();
            el.selectionStart = start + prefix.length;
            el.selectionEnd = end + prefix.length;
            el.dispatchEvent(new Event('input', { bubbles: true }));
        },

        insertList(type = 'ul') {
            if (this.editorMode === 'visual') {
                const visualEl = document.getElementById('visualEditorContainer');
                if (visualEl) {
                    visualEl.focus();
                    const cmd = type === 'ol' ? 'insertOrderedList' : 'insertUnorderedList';
                    document.execCommand(cmd, false, null);
                    this.syncFromVisual();
                }
                return;
            }

            if (this.editorMode === 'html') {
                const tag = type === 'ol' ? 'ol' : 'ul';
                this.insertFormat(`<${tag}>\n  <li>`, `</li>\n</${tag}>`, 'Poin Daftar');
            } else {
                const prefix = type === 'ol' ? '1. ' : '- ';
                this.insertLineFormat(prefix);
            }
        },

        insertDivider() {
            if (this.editorMode === 'visual') {
                const visualEl = document.getElementById('visualEditorContainer');
                if (visualEl) {
                    visualEl.focus();
                    document.execCommand('insertHorizontalRule', false, null);
                    this.syncFromVisual();
                }
                return;
            }

            if (this.editorMode === 'html') {
                this.insertFormat('\n<hr class="my-6 border-slate-200">\n');
            } else {
                this.insertFormat('\n\n---\n\n');
            }
        },

        insertTable() {
            const sampleHtmlTable = '\n<table class="w-full text-left text-sm border-collapse my-4">\n  <thead>\n    <tr class="bg-slate-100 font-bold">\n      <th class="px-3 py-2 border">No</th>\n      <th class="px-3 py-2 border">Agenda / Kegiatan</th>\n      <th class="px-3 py-2 border">Lokasi</th>\n    </tr>\n  </thead>\n  <tbody>\n    <tr>\n      <td class="px-3 py-2 border">1</td>\n      <td class="px-3 py-2 border">Upacara Pembukaan</td>\n      <td class="px-3 py-2 border">Stadion Si Jalak Harupat</td>\n    </tr>\n  </tbody>\n</table>\n\n';

            if (this.editorMode === 'visual') {
                const visualEl = document.getElementById('visualEditorContainer');
                if (visualEl) {
                    visualEl.focus();
                    document.execCommand('insertHTML', false, sampleHtmlTable);
                    this.syncFromVisual();
                }
                return;
            }

            if (this.editorMode === 'html') {
                this.insertFormat('', '', sampleHtmlTable);
            } else {
                const sampleTable = '\n| No | Nama Agenda / Kegiatan | Keterangan / Lokasi |\n|---|---|---|\n| 1 | Upacara Pembukaan Kejuaraan | Stadion Si Jalak Harupat |\n| 2 | Perlombaan Olahraga Tradisional | Lapangan KORMI Kab. Bandung |\n| 3 | Penyerahan Medali & Piagam | Gedung Budaya Sabilulungan |\n\n';
                this.insertFormat('', '', sampleTable);
            }
        },

        insertCallout(type = 'info') {
            if (this.editorMode === 'visual' || this.editorMode === 'html') {
                const quoteHtml = '<blockquote class="border-l-4 border-emerald-500 bg-emerald-50 p-4 italic my-4">\n  "Kutipan pernyataan narasumber..."\n  <footer class="text-xs font-bold text-slate-500 mt-2">— Nama Narasumber / Tokoh</footer>\n</blockquote>';
                const infoHtml = '<div class="p-4 rounded-xl bg-blue-50 border border-blue-200 text-blue-900 my-4">\n  <strong>ℹ️ INFORMASI:</strong> Tulis rincian informasi di sini...\n</div>';
                const htmlToInsert = type === 'quote' ? quoteHtml : infoHtml;

                if (this.editorMode === 'visual') {
                    const visualEl = document.getElementById('visualEditorContainer');
                    if (visualEl) {
                        visualEl.focus();
                        document.execCommand('insertHTML', false, htmlToInsert);
                        this.syncFromVisual();
                    }
                    return;
                }
                this.insertFormat('', '', htmlToInsert);
                return;
            }

            let icon = 'ℹ️';
            let title = 'INFORMASI PENTING';
            if (type === 'quote') {
                this.insertFormat('> ', '\n\n*— Kutipan Tokoh / Narasumber*');
                return;
            }
            if (type === 'alert') {
                icon = '⚠️';
                title = 'PERHATIAN / CATATAN KHUSUS';
            }
            const callout = `\n> ${icon} **${title}**\n> Tulis rincian pesan atau catatan penting di sini...\n\n`;
            this.insertFormat('', '', callout);
        },

        insertLink() {
            const url = prompt('Masukkan URL Tautan Web:', 'https://');
            if (!url) return;

            if (this.editorMode === 'visual') {
                const visualEl = document.getElementById('visualEditorContainer');
                if (visualEl) {
                    visualEl.focus();
                    document.execCommand('createLink', false, url);
                    this.syncFromVisual();
                }
                return;
            }

            if (this.editorMode === 'html') {
                this.insertFormat(`<a href="${url}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline font-semibold">`, '</a>', 'Teks Tautan');
            } else {
                this.insertFormat('[', `](${url})`, 'Teks Tautan');
            }
        },

        triggerImageUpload() {
            const input = document.getElementById('inputUploadFotoArtikel');
            if (input) {
                input.click();
            }
        },

        async handleDirectImageUpload(event) {
            const file = event.target.files && event.target.files[0];
            if (!file) return;

            // Format yang sama dengan allowlist rute /berkas/{key}
            // (App\Support\BerkasKonten::EKSTENSI_DIIZINKAN). Dulu SVG lolos
            // pemeriksaan di sini dan rule server hanya "image", jadi objek
            // .svg sempat tertulis lalu 404 permanen di halaman artikel (F-2).
            const tipe = (file.type || '').toLowerCase();
            const ekstensi = ((file.name || '').split('.').pop() || '').toLowerCase();
            const rasterBoleh = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'];
            const ekstensiBoleh = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

            if (!rasterBoleh.includes(tipe) && !ekstensiBoleh.includes(ekstensi)) {
                const label = ekstensi || tipe || 'berkas';
                alert('Foto artikel hanya menerima JPG, JPEG, PNG, WEBP, atau GIF (maks 10 MB). Format .' + label + ' tidak didukung, jadi berkas tidak diunggah.');
                event.target.value = '';
                return;
            }

            if (file.size > 10 * 1024 * 1024) {
                alert('Ukuran foto artikel maksimal 10 MB. Berkas ini ' + (file.size / 1024 / 1024).toFixed(1) + ' MB, jadi tidak diunggah.');
                event.target.value = '';
                return;
            }

            this.isUploadingImage = true;
            const caption = prompt('Masukkan Keterangan / Caption Gambar (Opsional):', file.name.replace(/\.[^/.]+$/, "")) || 'Dokumentasi KORMI Kab. Bandung';

            // Kompres gambar agar unggahan ringan (≤ 1 MB, sisi terpanjang 1600 px).
            let berkas = file;
            if (typeof window.compressImageClientSide === 'function') {
                try {
                    const terkompres = await window.compressImageClientSide(file, {
                        maxSizeMB: 1,
                        maxWidthOrHeight: 1600,
                        initialQuality: 0.85,
                    });
                    if (terkompres) {
                        berkas = terkompres;
                    }
                } catch (e) {
                    berkas = file;
                }
            }

            try {
                const formData = new FormData();
                formData.append('foto', berkas);

                const csrfToken = tokenCsrfSisiKlien();

                const kirimUnggahan = (token) => fetch('/admin/berita/upload-foto-konten', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': token,
                        'Accept': 'application/json',
                    },
                    body: formData
                });

                let response = await kirimUnggahan(csrfToken);

                // Token halaman sudah basi (sesi kedaluwarsa/login ulang di tab lain).
                // Ambil token hidup lalu ulangi sekali: pengguna tidak perlu memilih
                // ulang berkasnya, dan kompresi di atas tidak perlu dikerjakan lagi.
                if (response.status === 419) {
                    const tokenBaru = await sinkronkanTokenCsrf();

                    if (tokenBaru) {
                        response = await kirimUnggahan(tokenBaru);
                    } else {
                        tampilkanPeringatanSesi();
                    }
                }

                let hasil = null;
                try {
                    hasil = await response.json();
                } catch (e) {
                    hasil = null; // Balasan bukan JSON (mis. halaman error) — tangani di bawah.
                }

                if (hasil && hasil.success && (hasil.url || hasil.path)) {
                    // Yang ditanam ke naskah HANYA referensi path (/berkas/<key>), bukan signed URL.
                    // Tanda tangan URL dicetak ulang lewat route tersebut setiap halaman dibuka.
                    const srcGambar = hasil.url || `/berkas/${hasil.path}`;

                    const imgHtml = `\n<figure class="my-6 text-center">\n  <img src="${srcGambar}" alt="${caption}" class="w-full rounded-2xl shadow-md border border-slate-100 object-cover">\n  <figcaption class="text-xs text-slate-500 mt-2 italic">Foto: ${caption}</figcaption>\n</figure>\n`;
                    
                    if (this.editorMode === 'md') {
                        const mdImg = `\n![${caption}](${srcGambar})\n*Foto: ${caption}*\n\n`;
                        this.insertFormat('', '', mdImg);
                    } else if (this.editorMode === 'visual') {
                        const visualEl = document.getElementById('visualEditorContainer');
                        if (visualEl) {
                            visualEl.focus();
                            document.execCommand('insertHTML', false, imgHtml);
                            this.syncFromVisual();
                        } else {
                            this.insertFormat('', '', imgHtml);
                        }
                    } else {
                        this.insertFormat('', '', imgHtml);
                    }

                    this.notifMessage = 'Foto berhasil diunggah ke storage dan disematkan ke naskah artikel!';
                    this.notifPasteMd = true;
                    setTimeout(() => { this.notifPasteMd = false; }, 3500);
                } else {
                    // Selalu tampilkan kegagalan (dulu `result.message` yang sudah tidak
                    // didefinisikan -> ReferenceError, dan balasan non-JSON diam-diam).
                    const pesan = (hasil && hasil.errors && hasil.errors.foto && hasil.errors.foto[0])
                        || (hasil && hasil.message)
                        || 'Server menolak berkas (HTTP ' + response.status + ').';
                    alert('Gagal mengunggah foto: ' + pesan);
                }
            } catch (err) {
                console.error(err);
                alert('Terjadi kesalahan saat mengunggah foto ke server.');
            } finally {
                this.isUploadingImage = false;
                event.target.value = ''; // Reset input file
            }
        },

        insertEmbedImage() {
            const pilihan = confirm("Pilih 'OK' untuk UPLOAD FOTO dari Komputer (Otomatis ke Storage),\natau 'Cancel' untuk memasukkan URL Web Gambar Eksternal?");
            if (pilihan) {
                this.triggerImageUpload();
            } else {
                const url = prompt('Masukkan URL Gambar / Dokumentasi Eksternal:', 'https://');
                if (url) {
                    const caption = prompt('Masukkan Keterangan Gambar:', 'Dokumentasi KORMI Kab. Bandung') || 'Dokumentasi KORMI';
                    if (this.editorMode === 'html' || this.editorMode === 'visual') {
                        this.insertFormat(`\n<figure class="my-6 text-center"><img src="${url}" alt="${caption}" class="w-full rounded-2xl shadow-md border border-slate-100"><figcaption class="text-xs text-slate-500 mt-2 italic">Foto: ${caption}</figcaption></figure>\n`);
                    } else {
                        this.insertFormat(`\n![${caption}](${url})\n*Foto: ${caption}*\n\n`);
                    }
                }
            }
        },

        findAndReplaceAll() {
            if (!this.searchWord) return;
            const el = document.getElementById('textareaNaskahBerita');
            if (!el) return;
            const regex = new RegExp(this.searchWord, 'gi');
            el.value = el.value.replace(regex, this.replaceWord);
            el.dispatchEvent(new Event('input', { bubbles: true }));
        },

        bersihkanFormat() {
            if (!confirm('Bersihkan tag/formatting khusus dari teks?')) return;
            const el = document.getElementById('textareaNaskahBerita');
            if (!el) return;
            const start = el.selectionStart;
            const end = el.selectionEnd;
            const text = el.value;
            
            if (start !== end) {
                let sel = text.substring(start, end);
                sel = sel.replace(/<[^>]*>?/gm, '').replace(/[\*_~`#]/g, '');
                el.value = text.substring(0, start) + sel + text.substring(end);
            } else {
                el.value = text.replace(/<[^>]*>?/gm, '').replace(/[\*_~`#]/g, '');
            }
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
    };
};

window.createLucideIcons = () => {
    try {
        createIcons({ icons });
    } catch (e) {
        // Safe catch
    }
};

let initTimer = null;
const initIcons = () => {
    window.createLucideIcons();
};

// ---------- Token CSRF hidup & pemulihan sesi (419) ----------
// Livewire membaca token dari <meta name="csrf-token"> pada setiap commit, tetapi
// meta itu dicetak sekali saat halaman dimuat. Token CSRF sendiri melekat pada sesi,
// sehingga halaman yang dibiarkan terbuka sampai sesi kedaluwarsa (bawaan 120 menit),
// sesi yang dibuat ulang saat login di tab lain, atau penyimpanan sesi yang hilang
// karena redeploy membuat token di halaman jadi basi: setiap POST dijawab 419 dan
// form terlihat macet. Sinkronkan token dari /token-csrf, jangan langsung reload.
const URL_TOKEN_CSRF = '/token-csrf';
const JEDA_SINKRON_TOKEN_MS = 4 * 60 * 1000;
const BATAS_AKTIVITAS_MS = 15 * 60 * 1000;
const JEDA_PERINGATAN_SESI_MS = 30 * 1000;
let janjiSinkronToken = null;
let waktuAktivitasTerakhir = Date.now();
let waktuPeringatanSesi = 0;

function tokenCsrfSisiKlien() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || document.querySelector('input[name="_token"]')?.value
        || '';
}

function metaTokenCsrf() {
    let meta = document.querySelector('meta[name="csrf-token"]');

    if (! meta) {
        meta = document.createElement('meta');
        meta.setAttribute('name', 'csrf-token');
        document.head.appendChild(meta);
    }

    return meta;
}

// Mengambil token sesi terkini lalu menuliskannya ke meta tag. Janji yang sama
// dipakai ulang selama permintaan masih berjalan, supaya satu tab tidak menembak
// endpoint ini berkali-kali (sinkron otomatis + pemulihan 419 + unggah serentak).
function sinkronkanTokenCsrf() {
    if (janjiSinkronToken) {
        return janjiSinkronToken;
    }

    janjiSinkronToken = fetch(URL_TOKEN_CSRF, {
        headers: { 'Accept': 'application/json' },
        credentials: 'same-origin',
    })
        .then((respon) => (respon.ok ? respon.json() : null))
        .then((data) => {
            const token = data && data.token ? data.token : null;

            if (token) {
                metaTokenCsrf().setAttribute('content', token);
            }

            return token;
        })
        .catch(() => null)
        .finally(() => { janjiSinkronToken = null; });

    return janjiSinkronToken;
}

// Penanda ringan bahwa simpanan terakhir tidak masuk. Dulu 419 ditelan diam-diam,
// jadi pengguna terus mengetik di form yang sudah mati tanpa tahu apa pun.
function tampilkanPeringatanSesi() {
    if (Date.now() - waktuPeringatanSesi < JEDA_PERINGATAN_SESI_MS
        || document.getElementById('peringatan-sesi')) {
        return;
    }

    waktuPeringatanSesi = Date.now();

    const bar = document.createElement('div');
    bar.id = 'peringatan-sesi';
    bar.setAttribute('role', 'alert');
    bar.className = 'fixed bottom-24 left-1/2 z-[60] w-[min(92vw,28rem)] -translate-x-1/2 rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 shadow-lg';
    bar.innerHTML = '<div class="flex items-start gap-3">'
        + '<p class="flex-1">Sesi halaman ini berakhir. Token diperbarui otomatis &mdash; ulangi tindakan terakhir Anda, atau muat ulang bila masih gagal.</p>'
        + '<button type="button" data-muat-ulang class="shrink-0 rounded-lg border border-amber-300 px-2 py-1 text-xs font-medium hover:bg-amber-100">Muat ulang</button>'
        + '</div>';

    bar.querySelector('[data-muat-ulang]')?.addEventListener('click', () => window.location.reload());
    document.body.appendChild(bar);
}

// Hanya tab yang terlihat dan benar-benar dipakai yang diperpanjang sesi CSRF-nya;
// tab yang ditinggal menganggur tetap kedaluwarsa seperti semula.
['pointerdown', 'keydown', 'input'].forEach((namaEvent) => {
    document.addEventListener(namaEvent, () => {
        waktuAktivitasTerakhir = Date.now();
    }, { capture: true, passive: true });
});

setInterval(() => {
    if (document.visibilityState !== 'visible') {
        return;
    }

    if (Date.now() - waktuAktivitasTerakhir > BATAS_AKTIVITAS_MS) {
        return;
    }

    sinkronkanTokenCsrf();
}, JEDA_SINKRON_TOKEN_MS);

// Tab yang kembali dari tiduran (laptop ditutup semalaman) adalah sumber 419 paling
// sering: token disinkronkan sebelum pengguna sempat mengirim commit pertama.
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        sinkronkanTokenCsrf();
    }
});

// 1. Initial DOM & Livewire SPA Navigation Hooks
document.addEventListener('DOMContentLoaded', initIcons);
document.addEventListener('livewire:navigated', () => {
    window.createLucideIcons();
    // wire:navigate menukar <body> saja, jadi meta CSRF bawaan dari halaman
    // pertama bisa lebih tua daripada sesinya.
    sinkronkanTokenCsrf();
    if (window.location.hash) {
        const target = document.querySelector(window.location.hash);
        if (target) target.scrollIntoView({ behavior: 'smooth' });
    }
});

// 2. Livewire 3 Morph & Commit Hooks
document.addEventListener('livewire:initialized', () => {
    initIcons();

    Livewire.hook('commit', ({ succeed }) => {
        succeed(() => {
            initIcons();
        });
    });

    // Prevent automatic reload loops and default alert dialogs on temporary request failures
    Livewire.hook('request', ({ fail }) => {
        fail(({ status, preventDefault }) => {
            if (status !== 419) {
                return;
            }

            // Bawaan Livewire: confirm() berbahasa Inggris lalu window.location.reload(),
            // yang membuang seluruh isian form. preventDefault() dipertahankan, tetapi
            // kegagalannya tidak lagi ditelan diam-diam — token sesi terkini diambil
            // supaya commit berikutnya (ketikan selanjutnya) langsung diterima server.
            preventDefault();

            sinkronkanTokenCsrf().then((token) => {
                if (! token) {
                    console.warn('[Livewire] Sesi berakhir dan token CSRF gagal diperbarui.');
                }

                tampilkanPeringatanSesi();
            });
        });
    });
});
