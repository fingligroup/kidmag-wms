<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Journal;
use App\Services\Marketplace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TestModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_test_mode_logs_reads_and_writes_without_contacting_ozon(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api-seller.ozon.ru/v3/posting/fbs/get' => Http::response(['result' => ['status' => 'awaiting_packaging']]),
            'https://api-seller.ozon.ru/v4/posting/fbs/ship' => Http::response(['result' => []]),
        ]);
        $account = (object) ['name' => 'Тестовый кабинет', 'client_id' => '123', 'api_key' => Crypt::encryptString('hidden-key')];
        $products = [['id' => 576454, 'quantity' => 2, 'marked' => false]];
        $marketplace = app(Marketplace::class);
        $this->assertTrue($marketplace->testMode());
        $this->assertNull($marketplace->shipments($account));
        $this->assertSame([], $marketplace->productCards($account, ['ARTICLE']));
        $result = $marketplace->ship($account, '1701', $products, 'operation-1');

        $this->assertSame('simulated', $result['outcome']);
        Http::assertNothingSent();
        $path = storage_path('logs/marketplace-test.log');
        $raw = File::get($path);
        $this->assertStringNotContainsString('hidden-key', $raw);
        $records = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES));
        $this->assertCount(3, $records);
        $this->assertSame('https://api-seller.ozon.ru/v4/posting/fbs/list', $records[0]['request']['url']);
        $this->assertSame('https://api-seller.ozon.ru/v3/product/info/list', $records[1]['request']['url']);
        $record = $records[2];
        $this->assertSame('Подтвердить сборку отправления Ozon №1701', $record['description']);
        $this->assertSame('POST', $record['request']['method']);
        $this->assertSame('https://api-seller.ozon.ru/v4/posting/fbs/ship', $record['request']['url']);
        $this->assertSame('1701', $record['request']['body']['posting_number']);
        $this->assertSame([['product_id' => 576454, 'quantity' => 2]], $record['request']['body']['packages'][0]['products']);

        $marketplace->setTestMode(false);
        $this->assertSame('sent', $marketplace->ship($account, '1701', $products, 'operation-2')['outcome']);
        Http::assertSentCount(2);
        $this->assertSame($raw, File::get($path));
        $activity = app(Journal::class)->page('activity', null)['entries'];
        $this->assertSame('sent', $activity[0]['outcome']);
        $this->assertSame('operation-2', $activity[0]['operation_id']);
        $this->assertSame(200, $activity[0]['http_status']);
        $this->assertArrayNotHasKey('headers', $activity[0]['request']);
    }

    public function test_terminal_replays_the_same_completion_without_another_log_entry(): void
    {
        config(['wms.demo' => true]);
        $this->seed();
        $auth = $this->postJson('/api/v1/tsd/login', [
            'email' => 'worker@kidmag.local', 'password' => '12345678',
        ])->assertOk()->json('token');
        $list = DB::table('picking_lists')->insertGetId(['created_at' => now()]);
        $row = DB::table('shipments')->where('posting', '1701');
        $row->update(['list_id' => $list, 'status' => 'assigned']);
        $id = $row->value('id');
        $event = [
            'id' => (string) Str::uuid(), 'shipment_id' => $id,
            'row_code' => "L{$list}-{$id}", 'event' => 'complete',
            'scans' => [['barcode' => '2050000111111', 'mark' => '010205000011111121DEMO']],
        ];

        Http::preventStrayRequests();
        $this->withToken($auth)->postJson('/api/v1/tsd/events', $event)->assertOk()->assertJson(['status' => 'simulated']);
        $this->withToken($auth)->postJson('/api/v1/tsd/events', $event)->assertOk()->assertJson(['status' => 'simulated']);
        Http::assertNothingSent();
        $this->assertCount(1, file(storage_path('logs/marketplace-test.log'), FILE_IGNORE_NEW_LINES));
        $this->assertDatabaseCount('picking_events', 1);

        // Older files identify the worker through the picking event, without an actor_id field.
        $path = storage_path('logs/marketplace-test.log');
        $legacy = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        unset($legacy['actor_id']);
        File::put($path, json_encode($legacy, JSON_THROW_ON_ERROR).PHP_EOL);
        $worker = DB::table('users')->where('email', 'worker@kidmag.local')->value('name');
        $this->actingAs(User::factory()->create(['role' => 'manager']));
        $this->putJson('/wms/settings/journal', ['journal_enabled' => true])->assertOk();
        $this->getJson('/wms/journal?source=test')->assertOk()
            ->assertJsonPath('entries.0.actor', $worker)
            ->assertJsonPath('entries.0.outcome', 'simulated')
            ->assertJsonPath('entries.0.request.body.posting_number', '1701')
            ->assertJsonMissingPath('entries.0.request.headers');
        $this->getJson('/wms/journal?source=picking')->assertOk()
            ->assertJsonPath('entries.0.actor', $worker)
            ->assertJsonPath('entries.0.operation_id', $event['id']);
    }

    public function test_journal_visibility_and_file_paging(): void
    {
        $this->getJson('/wms/journal')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'worker']));
        $this->getJson('/wms/journal')->assertForbidden();
        $this->putJson('/wms/settings/journal', ['journal_enabled' => true])->assertForbidden();

        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager);
        $this->getJson('/wms/journal')->assertNotFound();
        $this->putJson('/wms/settings/journal', ['journal_enabled' => true])->assertOk();
        $this->getJson('/wms/workspace')->assertJsonPath('journal_enabled', true)->assertJsonPath('test_mode', true);

        for ($i = 1; $i <= 35; $i++) {
            app(Journal::class)->record(['description' => "Действие {$i}", 'details' => ['Payload' => str_repeat('а', 400)]]);
        }
        $cursor = $this->getJson('/wms/journal')->assertOk()->assertJsonCount(30, 'entries')
            ->assertJsonPath('entries.0.description', 'Действие 35')
            ->assertJsonPath('entries.29.description', 'Действие 6')->json('next');
        app(Journal::class)->record(['description' => 'Новое действие']);
        $this->getJson('/wms/journal?cursor='.$cursor)->assertOk()->assertJsonCount(6, 'entries')
            ->assertJsonPath('entries.0.description', 'Действие 5')
            ->assertJsonPath('entries.5.actor', $manager->name)->assertJsonPath('next', null);
        $this->putJson('/wms/settings/journal', ['journal_enabled' => false])->assertOk();
        $this->getJson('/wms/journal')->assertNotFound();
    }
}
