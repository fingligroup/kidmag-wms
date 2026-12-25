<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_accounts', fn (Blueprint $table) => $table->string('marking_inn', 12)->nullable());
        Schema::table('shipments', fn (Blueprint $table) => $table->unsignedBigInteger('label_task_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('shipments', fn (Blueprint $table) => $table->dropColumn('label_task_id'));
        Schema::table('marketplace_accounts', fn (Blueprint $table) => $table->dropColumn('marking_inn'));
    }
};
