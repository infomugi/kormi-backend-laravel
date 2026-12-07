<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Kormi\AngketApmo;
use App\Support\DataLaporanApmoPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LaporanApmoPdfController extends Controller
{
    public function __invoke(Request $request, AngketApmo $isian)
    {
        $pengguna = $request->user();

        abort_unless($pengguna && $isian->pengguna_id === $pengguna->id, 403);

        $pdf = Pdf::loadView('pdf.apmo.laporan', app(DataLaporanApmoPdf::class)->data($isian, $pengguna->nama_lengkap))
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', true)
            ->setOption('isPhpEnabled', true)
            ->setOption('defaultFont', 'DejaVu Sans');

        $nama = Str::slug($isian->nama_lengkap ?: 'responden') ?: 'responden';
        $tanggal = Carbon::parse($isian->dibuat_pada)->timezone('Asia/Jakarta')->format('Y-m-d');

        $respons = $pdf->download("Laporan-Survey-APMO-{$nama}-{$tanggal}.pdf");

        // Berkas memuat data pribadi responden (nama, usia, tinggi/berat, alamat, foto). Header
        // disamakan dengan jalur admin (Backend\Apmo\UnduhPdfIsianApmoController) supaya cache
        // bersama/proxy tidak menyimpannya. Header tidak mengubah isi PDF.
        $respons->setPrivate();
        $respons->headers->set('Cache-Control', 'no-store, private');

        return $respons;
    }
}
