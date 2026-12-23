<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('wms_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('test_mode')->default(true);
        });
        DB::table('wms_settings')->insert(['id' => 1, 'test_mode' => true]);

        Schema::create('marketplace_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('client_id')->unique();
            $table->text('api_key')->nullable();
        });
        Schema::create('picking_lists', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at');
        });
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('marketplace_accounts');
            $table->foreignId('list_id')->nullable()->constrained('picking_lists');
            $table->string('posting');
            $table->string('status');
            $table->string('external_status')->nullable();
            $table->timestamp('deadline')->nullable();
            $table->json('products');
            $table->string('issue')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['account_id', 'posting']);
        });
        Schema::create('picking_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('shipment_id')->constrained('shipments');
            $table->foreignId('worker_id')->constrained('users');
            $table->string('description');
            $table->json('result');
            $table->timestamp('created_at');
        });
        Schema::create('terminal_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('digest', 64)->unique();
            $table->timestamp('expires_at');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('worker');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_tokens');
        Schema::dropIfExists('picking_events');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('picking_lists');
        Schema::dropIfExists('marketplace_accounts');
        Schema::dropIfExists('wms_settings');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('role'));
    }
};
