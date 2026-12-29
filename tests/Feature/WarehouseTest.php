<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WarehouseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wms.demo' => true]);
        $this->seed();
        $this->actingAs(User::factory()->create(['role' => 'manager']));
    }

    public function test_account_edit_sync_and_delete(): void
    {
        $this->putJson('/wms/settings', ['test_mode' => false])->assertOk();
        $fields = ['client_id' => '700', 'name' => 'Кабинет'];
        $this->postJson('/wms/accounts', $fields + ['api_key' => 'test-key'])->assertOk();
        $account = DB::table('marketplace_accounts')->where('client_id', '700');
        $url = '/wms/accounts/'.$account->value('id');
        $fields['name'] = 'Новое название';
        $this->putJson($url, $fields + ['api_key' => ''])->assertOk();
        $this->assertSame('test-key', Crypt::decryptString($account->value('api_key')));
        Http::fake(['*/v4/posting/fbs/list' => Http::sequence()
            ->push(['message' => 'Api-key is deactivated'], 403)
            ->push(['postings' => [[
                'posting_number' => '100-1', 'order_number' => '100', 'status' => 'awaiting_packaging',
                'products' => [['sku' => 909, 'offer_id' => 'ARTICLE', 'name' => 'Товар', 'quantity' => 2]],
            ]]])->push(['postings' => []]),
            '*/v3/product/info/list' => Http::response(['items' => [[
                'offer_id' => 'ARTICLE', 'barcodes' => ['001'], 'primary_image' => ['https://ozon.example/card.jpg'],
            ]]]),
        ]);
        $this->postJson('/wms/sync')->assertOk()->assertJsonCount(1, 'errors');
        $this->assertStringContainsString('деактивирован', $account->value('sync_error'));
        $this->putJson($url, $fields + ['api_key' => 'new-key'])->assertOk();
        $this->postJson('/wms/sync')->assertOk()->assertJson(['updated' => 1, 'errors' => []]);
        Http::assertSent(fn ($request) => $request->hasHeader('Api-Key', 'new-key'));
        $this->getJson('/wms/workspace')->assertJsonPath('orders.5.products.0.article', 'ARTICLE');
        $this->getJson('/wms/workspace')->assertJsonPath('orders.5.order_number', '100');
        $this->getJson('/wms/workspace')->assertJsonPath('orders.5.products.0.photo', 'https://ozon.example/card.jpg');
        DB::table('catalog_products')->insert([
            'code' => '000123', 'code_im' => '123', 'article' => 'SUPPLIER',
            'name' => 'Товар из 1С', 'barcode' => '001', 'photo' => 'https://marsgroup.ru/photo.jpg',
        ]);
        $this->postJson('/wms/sync')->assertOk()->assertJson(['updated' => 0, 'errors' => []]);
        $this->getJson('/wms/workspace')
            ->assertJsonPath('orders.5.products.0.oneName', 'Товар из 1С')
            ->assertJsonPath('orders.5.products.0.barcode', '001')
            ->assertJsonPath('orders.5.products.0.photo', 'https://marsgroup.ru/photo.jpg');
        $this->deleteJson($url)->assertOk();
        $this->assertNull($account->value('api_key'));
        $this->getJson('/wms/workspace')->assertJsonCount(1, 'accounts');
        $this->assertDatabaseHas('shipments', ['posting' => '100-1']);
    }

    public function test_sheet_keeps_product_and_account_details(): void
    {
        $this->postJson('/wms/lists', ['ids' => [1, 3]])->assertStatus(409);
        $this->assertDatabaseCount('picking_lists', 0);
        $this->putJson('/wms/shipments/1/barcodes', [
            'codes' => ['576454' => '2050000111111'],
            'products' => ['576454' => ['oneName' => 'Название из 1С', 'variant' => 'Зелёный']],
        ])->assertOk();
        $this->postJson('/wms/lists', ['ids' => [1], 'delivery' => 'FBS', 'pick_date' => '2026-12-21'])->assertOk();
        $this->deleteJson('/wms/accounts/1')->assertStatus(409);
        $this->putJson('/wms/accounts/1', ['client_id' => 'demo', 'name' => 'Другое имя'])->assertOk();
        $this->getJson('/wms/workspace')->assertOk()
            ->assertJsonPath('lists.0.pick_date', '2026-12-21')
            ->assertJsonPath('lists.0.rows.0.account', 'Демо Ozon')
            ->assertJsonPath('lists.0.rows.0.entity', 'ООО «Пример А»')
            ->assertJsonPath('lists.0.rows.0.products.0.oneName', 'Название из 1С')
            ->assertJsonPath('lists.0.rows.0.products.0.variant', 'Зелёный');
    }
}
