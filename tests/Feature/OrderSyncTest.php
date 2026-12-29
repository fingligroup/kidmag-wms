<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_imports_orders_at_the_configured_interval_and_sees_cancellations(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']));
        $this->putJson('/wms/settings', ['test_mode' => false])->assertOk();
        $this->travelTo(now()->startOfMinute());
        $accountId = DB::table('marketplace_accounts')->insertGetId([
            'name' => 'Ozon', 'client_id' => '123', 'api_key' => Crypt::encryptString('test-key'),
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api-seller.ozon.ru/v4/posting/fbs/list' => Http::sequence()->push([
                'postings' => [[
                    'posting_number' => '123-1-1', 'status' => 'awaiting_packaging',
                    'products' => [['sku' => 42, 'name' => 'Товар', 'quantity' => 1]],
                ]],
            ])->push(['postings' => [['posting_number' => '123-1-1', 'status' => 'cancelled']]])
                ->push(['postings' => []]),
        ]);

        $this->getJson('/wms/workspace')->assertOk()->assertJsonPath('orders_sync_interval', 15);
        $this->artisan('orders:sync')->assertSuccessful();
        $this->assertDatabaseHas('shipments', ['posting' => '123-1-1', 'account_id' => $accountId, 'status' => 'new']);

        $this->travel(14)->minutes();
        $this->artisan('orders:sync')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(1)->minutes();
        $this->artisan('orders:sync')->assertSuccessful();
        $this->assertDatabaseHas('shipments', ['posting' => '123-1-1', 'status' => 'canceled']);
        Http::assertSentCount(2);

        $this->putJson('/wms/settings/order-sync', ['interval' => 5])->assertOk()->assertJsonPath('interval', 5);
        $this->travel(5)->minutes();
        $this->artisan('orders:sync')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_manual_sync_shares_the_lock_and_resets_the_schedule(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']));
        $this->putJson('/wms/settings', ['test_mode' => false])->assertOk();
        $this->travelTo(now()->startOfMinute());
        DB::table('marketplace_accounts')->insert([
            'name' => 'Ozon', 'client_id' => '123', 'api_key' => Crypt::encryptString('test-key'),
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api-seller.ozon.ru/v4/posting/fbs/list' => Http::response(['postings' => []])]);

        $lock = fopen(storage_path('app/order-sync.lock'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX));
        try {
            $this->artisan('orders:sync')->assertSuccessful();
            $this->postJson('/wms/sync')->assertConflict();
            Http::assertNothingSent();
        } finally {
            fclose($lock);
        }

        $this->postJson('/wms/sync')->assertOk()->assertJson(['updated' => 0, 'errors' => []]);
        $this->artisan('orders:sync')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_manual_and_scheduled_sync_only_log_requests_in_test_mode(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']));
        $id = DB::table('marketplace_accounts')->insertGetId([
            'name' => 'Ozon', 'client_id' => '123', 'api_key' => Crypt::encryptString('test-key'),
        ]);
        Http::fake();

        $this->artisan('orders:sync')->assertSuccessful();
        $this->postJson('/wms/sync')->assertOk()->assertJson(['updated' => 0, 'errors' => [], 'simulated' => true]);
        Http::assertNothingSent();
        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseHas('marketplace_accounts', ['id' => $id, 'synced_at' => null, 'sync_error' => null]);
        $this->assertCount(2, file(storage_path('logs/marketplace-test.log'), FILE_IGNORE_NEW_LINES));
    }

    public function test_interval_requires_a_positive_integer_and_manager_access(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'worker']))
            ->putJson('/wms/settings/order-sync', ['interval' => 20])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'manager']))
            ->putJson('/wms/settings/order-sync', ['interval' => 0])->assertUnprocessable();
        $this->putJson('/wms/settings/order-sync', ['interval' => 1.5])->assertUnprocessable();
        $this->getJson('/wms/workspace')->assertJsonPath('orders_sync_interval', 15);
    }
}
