<?php

namespace App\Livewire\Backend\Kormi\Event;

use App\Models\Kormi\Event;
use App\Models\Kormi\EventKlasemenMedali;
use App\Models\Master\Kecamatan;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.admin')]
#[Title('Kelola Klasemen Medali Event FORKAB - KORMI CMS')]
class KlasemenKelola extends Component
{
    /**
     * RONDE 8 butir 3a: hanya kolom ini yang boleh ditulis. Sebelumnya $jenis dari browser
     * dipakai langsung sebagai kunci array lalu disisipkan ke update() — nilai asing membuat
     * "Undefined array key" / kolom tidak dikenal, bukan pesan yang bisa dipahami admin.
     */
    protected const KOLOM_MEDALI = [
        'emas' => 'jumlah_emas',
        'perak' => 'jumlah_perak',
        'perunggu' => 'jumlah_perunggu',
    ];

    public string $eventDipilih = '';
    public string $cari = '';
    public array $medaliData = [];

    public function mount(): void
    {
        $event = Event::first();
        if ($event) {
            $this->eventDipilih = $event->id;
            $this->muatDataKlasemen();
        }
    }

    public function updatedEventDipilih(): void
    {
        $this->muatDataKlasemen();
    }

    /**
     * RONDE 8 butir 3c: fungsi ini dulunya memanggil firstOrCreate() per kecamatan, jadi
     * sekadar MEMBUKA halaman (mount) atau MEMINDAHKAN dropdown event (updatedEventDipilih)
     * sudah menulis baris baru ke event_klasemen_medali — write-on-read. Sekarang fungsi ini
     * hanya membaca; pembuatan baris pindah ke aksi eksplisit siapkanBarisKecamatan().
     */
    public function muatDataKlasemen(): void
    {
        if (empty($this->eventDipilih)) {
            $this->medaliData = [];
            return;
        }

        $tersimpan = EventKlasemenMedali::where('event_id', $this->eventDipilih)
            ->get(['kecamatan_id', 'jumlah_emas', 'jumlah_perak', 'jumlah_perunggu', 'total_medali'])
            ->keyBy('kecamatan_id');

        $this->medaliData = [];

        foreach (Kecamatan::orderBy('nama_kecamatan')->get() as $kec) {
            $klasemen = $tersimpan->get($kec->id);

            $this->medaliData[$kec->id] = [
                'nama' => $kec->nama_kecamatan,
                'emas' => (int) ($klasemen->jumlah_emas ?? 0),
                'perak' => (int) ($klasemen->jumlah_perak ?? 0),
                'perunggu' => (int) ($klasemen->jumlah_perunggu ?? 0),
                'total' => (int) ($klasemen->total_medali ?? 0),
            ];
        }
    }

    /**
     * Aksi eksplisit pengganti write-on-read: menyiapkan baris 0 untuk kecamatan yang belum
     * punya entri pada event terpilih. Hanya di sini event_klasemen_medali boleh menambahan
     * baris dari layar klasemen.
     */
    public function siapkanBarisKecamatan(): void
    {
        if (empty($this->eventDipilih)) {
            $this->addError('eventDipilih', 'Pilih event terlebih dahulu.');

            return;
        }

        $dibuat = 0;

        foreach (Kecamatan::orderBy('nama_kecamatan')->get() as $kec) {
            $klasemen = EventKlasemenMedali::firstOrCreate(
                ['event_id' => $this->eventDipilih, 'kecamatan_id' => $kec->id],
                ['jumlah_emas' => 0, 'jumlah_perak' => 0, 'jumlah_perunggu' => 0, 'total_medali' => 0, 'peringkat' => 0]
            );

            if ($klasemen->wasRecentlyCreated) {
                $dibuat++;
            }
        }

        $this->hitungPeringkat();
        $this->muatDataKlasemen();

        session()->flash('pesan', $dibuat > 0
            ? "{$dibuat} baris kecamatan ditambahkan ke klasemen event ini."
            : 'Baris kecamatan untuk event ini sudah lengkap — tidak ada baris baru.');
    }

    /**
     * RONDE 8 butir 3a+3b: $jenis disaring lewat whitelist, baris dibaca dari basis data
     * (bukan dari state browser), total dihitung ulang, dan peringkat dihitung ulang untuk
     * seluruh kontingen event tersebut. Kolom peringkat inilah yang dipakai halaman FORKAB
     * /FOTRAD KABUPATEN dan API untuk menandai podium — sebelumnya tidak pernah ditulis,
     * sehingga isinya 0 untuk sebagian besar kecamatan.
     */
    public function updateMedali(string $kecamatanId, string $jenis, int|string $nilai): void
    {
        if (! array_key_exists($jenis, self::KOLOM_MEDALI)) {
            $this->addError('jenis', 'Jenis medali tidak dikenal. Gunakan emas, perak, atau perunggu.');
            session()->flash('pesan', 'Jenis medali tidak dikenal, jadi tidak ada yang diubah. Gunakan emas, perak, atau perunggu.');

            return;
        }

        if (empty($this->eventDipilih)) {
            $this->addError('eventDipilih', 'Pilih event terlebih dahulu.');
            session()->flash('pesan', 'Pilih event terlebih dahulu sebelum mengubah perolehan medali.');

            return;
        }

        $kolom = self::KOLOM_MEDALI[$jenis];

        $klasemen = EventKlasemenMedali::where('event_id', $this->eventDipilih)
            ->where('kecamatan_id', $kecamatanId)
            ->first();

        if (! $klasemen) {
            $this->addError('kecamatanId', 'Baris klasemen kecamatan tersebut belum ada. Klik "Siapkan baris kecamatan" terlebih dahulu.');
            session()->flash('pesan', 'Baris klasemen kecamatan itu belum ada. Klik "Siapkan baris kecamatan" terlebih dahulu.');

            return;
        }

        $klasemen->{$kolom} = max(0, (int) $nilai);
        $klasemen->total_medali = (int) $klasemen->jumlah_emas + (int) $klasemen->jumlah_perak + (int) $klasemen->jumlah_perunggu;
        $klasemen->save();

        $diperingkat = $this->hitungPeringkat();

        $this->muatDataKlasemen();

        session()->flash('pesan', 'Perolehan medali Kecamatan '
            . ($klasemen->kecamatan->nama_kecamatan ?? '-')
            . " berhasil diperbarui. Peringkat {$diperingkat} kontingen dihitung ulang.");
    }

    /**
     * Peringkat kontingen: emas -> perak -> perunggu -> total. Nilai seri memperoleh peringkat
     * yang sama (competition ranking). Update dikelompokkan per peringkat supaya jumlah query
     * tetap kecil walau kontingen banyak.
     */
    protected function hitungPeringkat(): int
    {
        $baris = EventKlasemenMedali::where('event_id', $this->eventDipilih)
            ->orderByDesc('jumlah_emas')
            ->orderByDesc('jumlah_perak')
            ->orderByDesc('jumlah_perunggu')
            ->orderByDesc('total_medali')
            ->get(['id', 'jumlah_emas', 'jumlah_perak', 'jumlah_perunggu', 'total_medali']);

        $kelompok = [];
        $peringkat = 0;
        $nilaiSebelumnya = null;

        foreach ($baris->values() as $index => $b) {
            $nilai = [(int) $b->jumlah_emas, (int) $b->jumlah_perak, (int) $b->jumlah_perunggu, (int) $b->total_medali];
            if ($nilai !== $nilaiSebelumnya) {
                $peringkat = $index + 1;
                $nilaiSebelumnya = $nilai;
            }
            $kelompok[$peringkat][] = $b->id;
        }

        foreach ($kelompok as $nilai => $ids) {
            EventKlasemenMedali::whereIn('id', $ids)->update(['peringkat' => $nilai]);
        }

        return $baris->count();
    }

    public function render()
    {
        $eventList = Event::orderByDesc('tahun_edisi')->get();

        $query = EventKlasemenMedali::with('kecamatan')
            ->where('event_id', $this->eventDipilih)
            ->when($this->cari, function ($q) {
                $q->whereHas('kecamatan', fn($kq) => $kq->where('nama_kecamatan', 'like', "%{$this->cari}%"));
            })
            ->orderByDesc('jumlah_emas')
            ->orderByDesc('jumlah_perak')
            ->orderByDesc('jumlah_perunggu')
            ->orderByDesc('total_medali');

        $klasemenList = $query->get();

        $totalEmas = EventKlasemenMedali::where('event_id', $this->eventDipilih)->sum('jumlah_emas');
        $totalPerak = EventKlasemenMedali::where('event_id', $this->eventDipilih)->sum('jumlah_perak');
        $totalPerunggu = EventKlasemenMedali::where('event_id', $this->eventDipilih)->sum('jumlah_perunggu');
        $totalSemua = $totalEmas + $totalPerak + $totalPerunggu;

        return view('livewire.backend.kormi.event.klasemen-kelola', [
            'eventList' => $eventList,
            'klasemenList' => $klasemenList,
            'totalEmas' => $totalEmas,
            'totalPerak' => $totalPerak,
            'totalPerunggu' => $totalPerunggu,
            'totalSemua' => $totalSemua,
            'top3' => $klasemenList->take(3),
        ]);
    }
}
