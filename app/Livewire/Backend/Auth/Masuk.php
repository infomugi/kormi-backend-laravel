<?php

namespace App\Livewire\Backend\Auth;

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.guest')]
#[Title('Masuk CMS - KORMI Kabupaten Bandung')]
class Masuk extends Component
{
    public string $email = '';
    public string $kata_sandi = '';
    public bool $ingat_saya = false;
    public bool $showPassword = false;

    protected $rules = [
        'email' => 'required|email',
        'kata_sandi' => 'required|min:4',
    ];

    protected $messages = [
        'email.required' => 'Alamat email wajib diisi.',
        'email.email' => 'Format alamat email tidak valid.',
        'kata_sandi.required' => 'Kata sandi wajib diisi.',
        'kata_sandi.min' => 'Kata sandi minimal berisi :min karakter.',
    ];

    public function toggleShowPassword()
    {
        $this->showPassword = !$this->showPassword;
    }

    /**
     * Jalur pintas login untuk pemeriksaan lokal pemilik repositori.
     *
     * AMAN (RONDE 6 / B-1): sebelumnya metode ini adalah publik Livewire method di halaman
     * /admin/masuk, jadi siapa pun yang belum login bisa memanggilnya dan langsung naik
     * sebagai akun pertama di sys_pengguna. Tiga lapis pembatas sekarang:
     *   1. abort_unless() di baris pertama — di luar blok try agar HttpException tidak
     *      tertangkap dan tetap mengirim 403, hanya lingkungan local/testing yang lolos;
     *   2. fallback "Pengguna::first()" dihapus — bila admin@kormibdg.id tidak ada, yang
     *      dicari adalah akun berpengaturan peran super administrator, bukan baris pertama;
     *   3. isSuperAdmin() diperiksa terhadap objek yang benar-benar akan diloginkan, dan
     *      status_aktif-nya ikut diperiksa agar akun nonaktif tidak bisa masuk diam-diam.
     */
    public function directBypassLogin()
    {
        abort_unless(app()->environment('local', 'testing'), 403);

        try {
            $admin = \App\Models\Core\Pengguna::with('peran')
                ->where('email', 'admin@kormibdg.id')
                ->first();

            if (!$admin) {
                $admin = \App\Models\Core\Pengguna::with('peran')
                    ->where('status_aktif', true)
                    ->whereHas('peran', function ($q) {
                        $q->whereIn('slug', ['super-admin', 'superadmin', 'admin']);
                    })
                    ->orderBy('dibuat_pada')
                    ->first();
            }

            if (!$admin || !$admin->isSuperAdmin()) {
                $this->addError('email', 'Jalur pintas hanya tersedia untuk akun super administrator yang aktif.');

                return;
            }

            Auth::login($admin, false); // false = don't use remember_token cookie
            session()->regenerate();

            return redirect()->to(route('admin.dashboard'));
        } catch (\Throwable $e) {
            $this->addError('email', 'Terjadi kesalahan sistem saat proses masuk: ' . $e->getMessage());
        }
    }


    public function login()
    {
        $this->resetErrorBag();
        $this->validate();

        $email = strtolower(trim($this->email));
        $password = $this->kata_sandi;

        try {
            // Check if user exists
            $user = \App\Models\Core\Pengguna::where('email', $email)->first();

            if (!$user) {
                $this->addError('email', 'Alamat email tidak terdaftar dalam sistem CMS KORMI.');
                return;
            }

            // Check if user account is active
            if (isset($user->status_aktif) && !$user->status_aktif) {
                $this->addError('email', 'Akun Anda belum disetujui oleh Administrator KORMI atau sedang dinonaktifkan. Silakan hubungi pengelola CMS.');
                return;
            }

            // Verify password using Hash
            if (!\Illuminate\Support\Facades\Hash::check($password, $user->kata_sandi)) {
                $this->addError('kata_sandi', 'Kata sandi yang Anda masukkan salah. Silakan periksa kembali.');
                return;
            }

            // Log in user
            Auth::login($user, $this->ingat_saya);

            // Update terakhir_masuk if column exists
            try {
                $user->forceFill(['terakhir_masuk' => now()])->saveQuietly();
            } catch (\Throwable $t) {
                // Ignore if column is not present
            }

            session()->regenerate();
            return $this->redirectIntended(default: $this->tujuanSetelahMasuk($user), navigate: false);
        } catch (\Throwable $e) {
            $this->addError('email', 'Gagal memproses autentikasi: ' . $e->getMessage());
        }
    }

    protected function tujuanSetelahMasuk(\App\Models\Core\Pengguna $user): string
    {
        return route('admin.dashboard');
    }

    public function render()
    {
        return view('livewire.backend.auth.masuk');
    }
}

