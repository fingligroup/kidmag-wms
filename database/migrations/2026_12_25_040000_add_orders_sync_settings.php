<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wms_settings', function (Blueprint $table) {
            $table->unsignedInteger('orders_sync_interval')->default(15);
            $table->timestamp('orders_sync_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('wms_settings', fn (Blueprint $table) => $table->dropColumn([
            'orders_sync_interval', 'orders_sync_started_at',
        ]));
    }
};
