<?php

namespace App\Livewire\Backend\Pengaturan;

use App\Models\Core\PengaturanSitus;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use App\Services\StorageService;

#[Layout('components.layouts.admin')]
#[Title('Pengaturan Situs - KORMI CMS')]
class PengaturanKelola extends Component
{
    use WithFileUploads;

    public string $tabAktif = 'umum';

    // Umum & Profil
    public string $nama_situs = '';
    public string $tagline_situs = '';
    public string $deskripsi_situs = '';
    public string $alamat_kantor = '';
    public string $gmaps_embed = '';

    // Kontak
    public string $email_kontak = '';
    public string $nomor_telepon = '';
    public string $nomor_whatsapp = '';
    public string $jam_operasional = '';

    // Media Sosial
    public string $instagram = '';
    public string $facebook = '';
    public string $youtube = '';
    public string $tiktok = '';
    public string $website_kormi_pusat = '';
    public string $website_kormi_jabar = '';

    // Logo & Branding
    public string $logo_path = '';
    public $uploadLogo = null;
    public string $favicon_path = '';
    public $uploadFavicon = null;

    protected function rules(): array
    {
        return [
            'nama_situs' => 'required|string|max:200',
            'tagline_situs' => 'nullable|string|max:255',
            'deskripsi_situs' => 'nullable|string|max:1000',
            'alamat_kantor' => 'nullable|string|max:500',
            'gmaps_embed' => 'nullable|string|max:2000',
            'email_kontak' => 'nullable|email|max:100',
            'nomor_telepon' => 'nullable|string|max:25',
            'nomor_whatsapp' => 'nullable|string|max:25',
            'jam_operasional' => 'nullable|string|max:100',
            'instagram' => 'nullable|string|max:200',
            'facebook' => 'nullable|string|max:200',
            'youtube' => 'nullable|string|max:200',
            'tiktok' => 'nullable|string|max:200',
            'website_kormi_pusat' => 'nullable|string|max:200',
            'website_kormi_jabar' => 'nullable|string|max:200',
            // Rule "image" tidak mengenal ICO (getimagesize PHP hanya mengembalikan
            // IMAGETYPE_ICO sementara validator image memetakan daftar jpg..webp+svg),
            // sehingga favicon .ico selalu gagal dengan pesan Inggris. "file" + "mimes"
            // membandingkan hasil tebak MIME dari isi berkas, dan StorageService tetap
            // memvalidasi magic byte. SVG dan ICO didukung di jalur upload gambar.
            'uploadLogo' => 'nullable|file|mimes:jpg,jpeg,png,webp,svg|max:5120',
            'uploadFavicon' => 'nullable|file|mimes:jpg,jpeg,png,webp,ico,svg|max:2048',
        ];
    }

    protected $messages = [
        // Field teks. Tanpa entri ini pesan jatuh ke terjemahan bawaan Laravel (Bahasa
        // Inggris) sehingga pengguna melihat "The nama situs field is required."
        'nama_situs.required' => 'Nama situs wajib diisi.',
        'nama_situs.string' => 'Nama situs harus berupa teks.',
        'nama_situs.max' => 'Nama situs maksimal :max karakter.',
        'tagline_situs.string' => 'Tagline situs harus berupa teks.',
        'tagline_situs.max' => 'Tagline situs maksimal :max karakter.',
        'deskripsi_situs.string' => 'Deskripsi situs harus berupa teks.',
        'deskripsi_situs.max' => 'Deskripsi situs maksimal :max karakter.',
        'alamat_kantor.string' => 'Alamat kantor harus berupa teks.',
        'alamat_kantor.max' => 'Alamat kantor maksimal :max karakter.',
        'gmaps_embed.string' => 'Kode embed peta harus berupa teks.',
        'gmaps_embed.max' => 'Kode embed peta maksimal :max karakter.',
        'email_kontak.email' => 'Format email kontak tidak valid, contoh: info@kormibdg.id.',
        'email_kontak.max' => 'Email kontak maksimal :max karakter.',
        'nomor_telepon.string' => 'Nomor telepon harus berupa teks.',
        'nomor_telepon.max' => 'Nomor telepon maksimal :max karakter.',
        'nomor_whatsapp.string' => 'Nomor WhatsApp harus berupa teks.',
        'nomor_whatsapp.max' => 'Nomor WhatsApp maksimal :max karakter.',
        'jam_operasional.string' => 'Jam operasional harus berupa teks.',
        'jam_operasional.max' => 'Jam operasional maksimal :max karakter.',
        'instagram.string' => 'Alamat Instagram harus berupa teks.',
        'instagram.max' => 'Alamat Instagram maksimal :max karakter.',
        'facebook.string' => 'Alamat Facebook harus berupa teks.',
        'facebook.max' => 'Alamat Facebook maksimal :max karakter.',
        'youtube.string' => 'Alamat YouTube harus berupa teks.',
        'youtube.max' => 'Alamat YouTube maksimal :max karakter.',
        'tiktok.string' => 'Alamat TikTok harus berupa teks.',
        'tiktok.max' => 'Alamat TikTok maksimal :max karakter.',
        'website_kormi_pusat.string' => 'Website KORMI Pusat harus berupa teks.',
        'website_kormi_pusat.max' => 'Website KORMI Pusat maksimal :max karakter.',
        'website_kormi_jabar.string' => 'Website KORMI Jawa Barat harus berupa teks.',
        'website_kormi_jabar.max' => 'Website KORMI Jawa Barat maksimal :max karakter.',
        'uploadLogo.required' => 'Logo wajib diunggah.',
        'uploadLogo.file' => 'Logo harus berupa berkas.',
        'uploadLogo.mimes' => 'Format logo harus JPG, JPEG, PNG, WEBP, atau SVG.',
        'uploadLogo.max' => 'Ukuran logo maksimal 5 MB.',
        'uploadFavicon.required' => 'Favicon wajib diunggah.',
        'uploadFavicon.file' => 'Favicon harus berupa berkas.',
        'uploadFavicon.mimes' => 'Format favicon harus JPG, PNG, WEBP, ICO, atau SVG.',
        'uploadFavicon.max' => 'Ukuran favicon maksimal 2 MB.',
    ];

    public function mount(): void
    {
        $this->nama_situs = PengaturanSitus::ambil('nama_situs', 'KORMI Kabupaten Bandung');
        $this->tagline_situs = PengaturanSitus::ambil('tagline_situs', 'Sehat, Bugar, Gembira, Luar Biasa!');
        $this->deskripsi_situs = PengaturanSitus::ambil('deskripsi_situs', '');
        $this->alamat_kantor = PengaturanSitus::ambil('alamat_kantor', '');
        $this->gmaps_embed = PengaturanSitus::ambil('gmaps_embed', '');

        $this->email_kontak = PengaturanSitus::ambil('email_kontak', '');
        $this->nomor_telepon = PengaturanSitus::ambil('nomor_telepon', '');
        $this->nomor_whatsapp = PengaturanSitus::ambil('nomor_whatsapp', '');
        $this->jam_operasional = PengaturanSitus::ambil('jam_operasional', 'Senin - Jumat: 08.00 - 16.00 WIB');

        $this->instagram = PengaturanSitus::ambil('instagram', '');
        $this->facebook = PengaturanSitus::ambil('facebook', '');
        $this->youtube = PengaturanSitus::ambil('youtube', '');
        $this->tiktok = PengaturanSitus::ambil('tiktok', '');
        $this->website_kormi_pusat = PengaturanSitus::ambil('website_kormi_pusat', '');
        $this->website_kormi_jabar = PengaturanSitus::ambil('website_kormi_jabar', '');

        $this->logo_path = PengaturanSitus::ambil('logo_path', '');
        $this->favicon_path = PengaturanSitus::ambil('favicon_path', '');
    }

    public function setTab(string $tab): void
    {
        $this->tabAktif = $tab;
    }

    public function simpan(): void
    {
        $this->validate();

        $storage = app(StorageService::class);

        // Nilai logo/favicon hanya diganti bila berkas baru BENAR-BENAR tersimpan, dan
        // objek lama dihapus setelahnya. Dengan begitu upload yang ditolak (format salah,
        // gangguan penyimpanan) tidak pernah menghilangkan brand yang sedang dipakai situs.
        if ($this->uploadLogo) {
            try {
                $pathLogo = $storage->uploadGambar($this->uploadLogo, 'pengaturan');
            } catch (\InvalidArgumentException $e) {
                $this->addError('uploadLogo', $e->getMessage());

                return;
            } catch (\RuntimeException $e) {
                report($e);
                $this->addError('uploadLogo', $e->getMessage());

                return;
            }

            if (!empty($this->logo_path) && $this->logo_path !== $pathLogo) {
                $storage->hapusFile($this->logo_path);
            }

            $this->logo_path = $pathLogo;
            $this->uploadLogo = null;
        }

        if ($this->uploadFavicon) {
            try {
                $pathFavicon = $storage->uploadGambar($this->uploadFavicon, 'pengaturan');
            } catch (\InvalidArgumentException $e) {
                $this->addError('uploadFavicon', $e->getMessage());

                return;
            } catch (\RuntimeException $e) {
                report($e);
                $this->addError('uploadFavicon', $e->getMessage());

                return;
            }

            if (!empty($this->favicon_path) && $this->favicon_path !== $pathFavicon) {
                $storage->hapusFile($this->favicon_path);
            }

            $this->favicon_path = $pathFavicon;
            $this->uploadFavicon = null;
        }

        $pengaturan = [
            'nama_situs' => ['nilai' => $this->nama_situs, 'kelompok' => 'umum'],
            'tagline_situs' => ['nilai' => $this->tagline_situs, 'kelompok' => 'umum'],
            'deskripsi_situs' => ['nilai' => $this->deskripsi_situs, 'kelompok' => 'umum'],
            'alamat_kantor' => ['nilai' => $this->alamat_kantor, 'kelompok' => 'umum'],
            'gmaps_embed' => ['nilai' => $this->gmaps_embed, 'kelompok' => 'umum'],

            'email_kontak' => ['nilai' => $this->email_kontak, 'kelompok' => 'kontak'],
            'nomor_telepon' => ['nilai' => $this->nomor_telepon, 'kelompok' => 'kontak'],
            'nomor_whatsapp' => ['nilai' => $this->nomor_whatsapp, 'kelompok' => 'kontak'],
            'jam_operasional' => ['nilai' => $this->jam_operasional, 'kelompok' => 'kontak'],

            'instagram' => ['nilai' => $this->instagram, 'kelompok' => 'sosmed'],
            'facebook' => ['nilai' => $this->facebook, 'kelompok' => 'sosmed'],
            'youtube' => ['nilai' => $this->youtube, 'kelompok' => 'sosmed'],
            'tiktok' => ['nilai' => $this->tiktok, 'kelompok' => 'sosmed'],
            'website_kormi_pusat' => ['nilai' => $this->website_kormi_pusat, 'kelompok' => 'sosmed'],
            'website_kormi_jabar' => ['nilai' => $this->website_kormi_jabar, 'kelompok' => 'sosmed'],

            'logo_path' => ['nilai' => $this->logo_path, 'kelompok' => 'branding'],
            'favicon_path' => ['nilai' => $this->favicon_path, 'kelompok' => 'branding'],
        ];

        foreach ($pengaturan as $kunci => $data) {
            PengaturanSitus::simpan($kunci, $data['nilai'], $data['kelompok']);
        }

        session()->flash('pesan', 'Pengaturan portal situs berhasil diperbarui!');
    }

    public function render()
    {
        return view('livewire.backend.pengaturan.pengaturan-kelola');
    }
}
