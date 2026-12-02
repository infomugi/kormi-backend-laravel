<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLE = 'kormi_periode_kepengurusan';

    public function up(): void
    {
        DB::table(self::TABLE)
            ->where('tahun_mulai', 2022)
            ->where('tahun_selesai', 2026)
            ->update([
                'nama_periode' => 'Masa Bakti 2025 - 2029',
                'tahun_mulai' => 2025,
                'tahun_selesai' => 2029,
            ]);
    }

    public function down(): void
    {
        DB::table(self::TABLE)
            ->where('tahun_mulai', 2025)
            ->where('tahun_selesai', 2029)
            ->update([
                'nama_periode' => 'Masa Bakti 2022 - 2026',
                'tahun_mulai' => 2022,
                'tahun_selesai' => 2026,
            ]);
    }
};
