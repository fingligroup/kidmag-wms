<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('marketplace_accounts', function (Blueprint $table) {
            $table->string('entity')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->string('sync_error')->nullable();
            $table->softDeletes();
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('delivery')->default('FBS');
        });
        Schema::table('picking_lists', function (Blueprint $table) {
            $table->date('pick_date')->nullable();
            $table->string('delivery')->default('FBS');
            $table->json('snapshot')->nullable();
        });
        $demo = DB::table('marketplace_accounts')->where('client_id', 'demo');
        $demo->update(['entity' => 'ООО «Пример А»']);
        $orders = DB::table('shipments')->where('account_id', $demo->value('id'));
        foreach ($orders->get() as $row) {
            $products = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
            foreach ($products as &$product) {
                $index = (int) $row->posting - 1701;
                $product += [
                    'article' => (string) (111111 + $index),
                    'oneArticle' => (string) (222222 + $index),
                    'oneName' => ['Питуссо Роскошь Детства', 'Кид Маг', 'Макси Кози'][$index] ?? $product['name'],
                    'variant' => $index === 0 ? 'Синий' : '',
                    'photo' => $index < 2 ? '/bicycle.svg' : null,
                ];
            }
            unset($product);
            DB::table('shipments')->where('id', $row->id)->update([
                'products' => json_encode($products, JSON_THROW_ON_ERROR),
                'delivery' => $row->posting === '1703' && !$row->list_id ? 'realFBS' : 'FBS',
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('marketplace_accounts', fn ($table) => $table->dropColumn(['entity', 'synced_at', 'sync_error', 'deleted_at']));
        Schema::table('shipments', fn ($table) => $table->dropColumn('delivery'));
        Schema::table('picking_lists', fn ($table) => $table->dropColumn(['pick_date', 'delivery', 'snapshot']));
    }
};
