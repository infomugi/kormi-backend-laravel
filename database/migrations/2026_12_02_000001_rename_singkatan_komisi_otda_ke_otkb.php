<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('kormi_komisi_inorga')
            ->where('singkatan', 'OTDA')
            ->update(['singkatan' => 'OTKB']);
    }

    public function down(): void
    {
        DB::table('kormi_komisi_inorga')
            ->where('singkatan', 'OTKB')
            ->update(['singkatan' => 'OTDA']);
    }
};
