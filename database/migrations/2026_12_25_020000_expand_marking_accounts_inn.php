<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('marking_accounts', fn (Blueprint $table) => $table->string('inn', 12)->change());
    }

    public function down(): void
    {
        if (DB::table('marking_accounts')->whereRaw('LENGTH(inn) > 10')->exists()) {
            throw new RuntimeException('Нельзя сузить поле ИНН при наличии сохранённых 12-значных ИНН.');
        }

        Schema::table('marking_accounts', fn (Blueprint $table) => $table->string('inn', 10)->change());
    }
};
