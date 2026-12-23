<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('wms_settings', function (Blueprint $table) {
            $table->string('catalog_url', 1024)->default('https://marsgroup.ru/wiki/katalog_nomenklatura.xml');
            $table->timestamp('catalog_synced_at')->nullable();
            $table->unsignedInteger('catalog_count')->default(0);
            $table->string('catalog_error')->nullable();
        });
        Schema::create('catalog_products', function (Blueprint $table) {
            $table->string('code', 100)->index();
            $table->string('code_im', 100)->index();
            $table->string('article')->index();
            $table->text('name');
            $table->string('barcode');
            $table->text('photo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_products');
        Schema::table('wms_settings', fn ($table) => $table->dropColumn([
            'catalog_url', 'catalog_synced_at', 'catalog_count', 'catalog_error',
        ]));
    }
};
