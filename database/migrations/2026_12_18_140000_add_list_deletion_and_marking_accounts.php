<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('picking_lists', fn (Blueprint $table) => $table->softDeletes());

        Schema::create('marking_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('inn', 10)->unique();
            $table->string('name', 180);
            $table->text('api_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marking_accounts');
        Schema::table('picking_lists', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
