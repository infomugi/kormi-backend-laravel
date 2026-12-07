<?php

namespace App\Http\Controllers\Backend\Apmo;

use App\Http\Controllers\Controller;
use App\Models\Kormi\AngketApmo;
use App\Support\DataLaporanApmoPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Unduh PDF satu isian Survei APMO dari daftar level-3 halaman admin.
 *
 * Berkas yang dihasilkan harus identik dengan PDF yang diunduh pemilik isian dari akun Duta:
 * view, opsi DomPDF, dan isi data memakai kontrak yang sama (DataLaporanApmoPdf). Tidak ada
 * penanda admin atau watermark tambahan. "Dicetak oleh" berisi nama akun pemilik isian; isian
 * yatim (tanpa akun) tetap boleh diunduh dan tercetak dengan tanda "—" dari view.
 */
class UnduhPdfIsianApmoController extends Controller
{
    public function __invoke(Request $request, AngketApmo $isian): Response
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $pdf = Pdf::loadView('pdf.apmo.laporan', app(DataLaporanApmoPdf::class)->data($isian, $isian->pengguna?->nama_lengkap))
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', true)
            ->setOption('isPhpEnabled', true)
            ->setOption('defaultFont', 'DejaVu Sans');

        $nama = Str::slug($isian->nama_lengkap ?: 'responden') ?: 'responden';
        $tanggal = Carbon::parse($isian->dibuat_pada)->timezone('Asia/Jakarta')->format('Y-m-d');

        $respons = $pdf->download("Laporan-Survey-APMO-{$nama}-{$tanggal}.pdf");

        // Berkas memuat data pribadi responden (nama, usia, tinggi/berat, foto). Jangan biarkan
        // cache bersama/proxy menyimpannya.
        $respons->setPrivate();
        $respons->headers->set('Cache-Control', 'no-store, private');

        return $respons;
    }
}
