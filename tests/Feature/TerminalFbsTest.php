<?php

namespace Tests\Feature;

use App\Services\Marketplace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TerminalFbsTest extends TestCase
{
    use RefreshDatabase;

    private const CIS = '010205000011111121SAMPLE-001';
    private const MARK = self::CIS."\x1d91ABC1\x1d92SIGNATURE";
    private const URL = 'https://api-seller.ozon.ru';

    public function test_test_completion_logs_marks_and_requests_only_the_ozon_label(): void
    {
        $row = $this->assignedRow();
        Http::fake([
            self::URL.'/v3/posting/fbs/package-label/create' => Http::response([
                'tasks' => [['task_id' => 90, 'task_type' => 'big_label']],
            ]),
            self::URL.'/v2/posting/fbs/package-label/get' => Http::sequence()
                ->push(['status' => ['code' => 'pending']])
                ->push(['status' => ['code' => 'completed'], 'file_url' => 'https://example.test/label.pdf']),
        ]);

        $this->event($row, 'deferred')->assertOk()->assertJsonPath('status', 'deferred');
        $this->event($row, 'working')->assertOk()->assertJsonPath('status', 'working');
        $this->postJson('/api/v1/tsd/marking/check', $row + ['unit' => 0, 'mark' => self::CIS])
            ->assertOk()->assertJsonPath('marking_message', 'Код отсканирован. Он будет передан в Ozon после сборки.');
        Http::assertNothingSent();
        $this->postJson('/api/v1/tsd/labels', $row)->assertConflict();
        $this->event($row, 'complete', $this->scans())->assertOk()->assertJson([
            'status' => 'simulated', 'marks_sent' => false,
        ]);
        Http::assertNothingSent();
        $entry = json_decode(trim(file_get_contents(storage_path('logs/marketplace-test.log'))), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(self::MARK, $entry['request']['body']['products'][0]['exemplars'][0]['marks'][0]['mark']);

        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertExactJson([
            'state' => 'ready', 'pdf_url' => 'https://example.test/label.pdf',
        ]);
        Http::assertSentInOrder([
            fn ($request) => $request->url() === self::URL.'/v3/posting/fbs/package-label/create'
                && $request->data() === ['posting_numbers' => ['1701']],
            fn ($request) => $request->url() === self::URL.'/v2/posting/fbs/package-label/get'
                && $request->data() === ['task_id' => 90],
            fn ($request) => $request->url() === self::URL.'/v2/posting/fbs/package-label/get'
                && $request->data() === ['task_id' => 90],
        ]);
    }

    public function test_ozon_label_refusal_does_not_confirm_a_test_assembly_at_ozon(): void
    {
        $row = $this->assignedRow();
        Http::fake([
            self::URL.'/v3/posting/fbs/package-label/create' => Http::response(['message' => 'The next postings are not ready'], 400),
        ]);

        $this->event($row, 'complete', $this->scans())->assertOk()->assertJsonPath('status', 'simulated');
        $this->postJson('/api/v1/tsd/labels', $row)->assertConflict()->assertJsonPath('message',
            'Ozon пока не выдаёт этикетку для этого отправления. Проверьте его статус в кабинете Ozon.');
        Http::assertSentCount(1);
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'simulated', 'label_task_id' => null]);
    }

    public function test_test_completion_cannot_print_when_the_debug_log_write_fails(): void
    {
        $row = $this->assignedRow();
        Http::fake();
        mkdir(storage_path('logs/marketplace-test.log'));

        $this->event($row, 'complete', $this->scans())->assertStatus(502);
        $this->postJson('/api/v1/tsd/labels', $row)->assertConflict();
        Http::assertNothingSent();
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'assigned']);
    }

    public function test_marketplace_rejection_blocks_completion_and_label_printing(): void
    {
        $row = $this->assignedRow();
        app(Marketplace::class)->setTestMode(false);
        $products = json_decode(DB::table('shipments')->where('id', $row['shipment_id'])->value('products'), true, flags: JSON_THROW_ON_ERROR);
        Http::fake([
            self::URL.'/v3/posting/fbs/get' => Http::response(['result' => ['status' => 'awaiting_packaging']]),
            self::URL.'/v6/fbs/posting/product/exemplar/create-or-get' => Http::response([
                'products' => [['product_id' => $products[0]['id'], 'exemplars' => [['exemplar_id' => 42, 'marks' => []]]]],
            ]),
            self::URL.'/v6/fbs/posting/product/exemplar/set' => Http::response(),
            self::URL.'/v5/fbs/posting/product/exemplar/status' => Http::response(['status' => 'ship_not_available']),
        ]);

        $this->event($row, 'complete', $this->scans())->assertUnprocessable()
            ->assertJsonPath('message', 'Ozon не принял данные экземпляров. Проверьте коды маркировки и требования заказа.');
        $this->postJson('/api/v1/tsd/labels', $row)->assertConflict();
        Http::assertNotSent(fn ($request) => $request->url() === self::URL.'/v4/posting/fbs/ship');
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'assigned']);
    }

    public function test_live_completion_preserves_assembly_when_label_printing_fails(): void
    {
        $row = $this->assignedRow();
        app(Marketplace::class)->setTestMode(false);
        $shipment = DB::table('shipments')->where('id', $row['shipment_id']);
        $products = json_decode($shipment->value('products'), true, flags: JSON_THROW_ON_ERROR);
        $products[0]['gtin'] = '';
        $products[0]['marked'] = null;
        $products[0]['quantity'] = 2;
        $shipment->update(['products' => json_encode($products, JSON_THROW_ON_ERROR)]);
        $productId = $products[0]['id'];
        $secondMark = ['mark' => '010205000011111121SAMPLE-002'."\x1d91ABC2\x1d92SIGNATURE", 'mark_type' => 'mandatory_mark'];
        $secondScan = ['barcode' => '2050000111111', 'mark' => $secondMark['mark']];
        $scans = [...$this->scans(), $secondScan];
        Http::fake([
            self::URL.'/v3/posting/fbs/get' => Http::sequence()
                ->push(['result' => ['status' => 'awaiting_packaging']])
                ->push(['result' => ['status' => 'awaiting_packaging']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'cancelled']]),
            self::URL.'/v6/fbs/posting/product/exemplar/create-or-get' => Http::response([
                'products' => [['product_id' => $productId, 'exemplars' => [
                    ['exemplar_id' => 42, 'marks' => []],
                    ['exemplar_id' => 43, 'marks' => [$secondMark]],
                ]]],
            ]),
            self::URL.'/v6/fbs/posting/product/exemplar/set' => Http::response(),
            self::URL.'/v5/fbs/posting/product/exemplar/status' => Http::response(['status' => 'ship_available']),
            self::URL.'/v4/posting/fbs/ship' => Http::response(['result' => ['1701']]),
            self::URL.'/v3/posting/fbs/package-label/create' => Http::sequence()
                ->push(['tasks' => [['task_id' => 90, 'task_type' => 'big_label']]])
                ->push(['tasks' => [['task_id' => 91, 'task_type' => 'big_label']]]),
            self::URL.'/v2/posting/fbs/package-label/get' => Http::sequence()
                ->push(['status' => ['code' => 'pending']])
                ->push(['status' => ['code' => 'error']])
                ->push(['status' => ['code' => 'completed'], 'file_url' => 'https://example.test/label.pdf'])
                ->push(['status' => ['code' => 'completed'], 'file_url' => 'https://example.test/label.pdf']),
        ]);

        $this->event($row, 'complete', [['barcode' => '2050000111111'], $secondScan])
            ->assertUnprocessable()->assertJsonPath('message', 'Отсканируйте Data Matrix с GTIN товара.');
        $this->event($row, 'complete', [['barcode' => '2050000111111', 'mark' => '012121SERIAL'], $secondScan])
            ->assertUnprocessable();
        $this->event($row, 'complete', [$secondScan, $secondScan])
            ->assertUnprocessable()->assertJsonPath('message', 'Код маркировки уже отсканирован.');
        Http::assertNothingSent();
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'assigned', 'issue' => null]);

        $eventId = (string) Str::uuid();
        $this->event($row, 'complete', $scans, $eventId)->assertOk()
            ->assertJsonPath('status', 'done')->assertJsonPath('marks_sent', true);
        $this->event($row, 'complete', $scans, $eventId)->assertOk()->assertJsonPath('status', 'done');
        Http::assertSentInOrder([
            fn ($request) => $request->url() === self::URL.'/v3/posting/fbs/get',
            fn ($request) => $request->url() === self::URL.'/v6/fbs/posting/product/exemplar/create-or-get',
            fn ($request) => $request->url() === self::URL.'/v6/fbs/posting/product/exemplar/set'
                && $request['posting_number'] === '1701' && $request['products'][0]['exemplars'] === [
                    ['exemplar_id' => 42, 'marks' => [['mark' => self::MARK, 'mark_type' => 'mandatory_mark']]],
                    ['exemplar_id' => 43, 'marks' => [$secondMark]],
                ],
            fn ($request) => $request->url() === self::URL.'/v5/fbs/posting/product/exemplar/status',
            fn ($request) => $request->url() === self::URL.'/v4/posting/fbs/ship',
        ]);
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('state', 'pending');
        Http::assertNotSent(fn ($request) => $request->url() === self::URL.'/v3/posting/fbs/package-label/create');
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson('/api/v1/tsd/labels', $row)->assertStatus(502);
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'done', 'label_task_id' => null]);
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('pdf_url', 'https://example.test/label.pdf');
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'done', 'label_task_id' => 91]);
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('pdf_url', 'https://example.test/label.pdf');
        $this->postJson('/api/v1/tsd/labels', $row)->assertConflict();
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'canceled']);
    }

    private function assignedRow(): array
    {
        config(['wms.demo' => true]);
        $this->seed();
        $token = $this->postJson('/api/v1/tsd/login', [
            'email' => 'worker@kidmag.local', 'password' => '12345678',
        ])->assertOk()->json('token');
        $this->withToken($token);
        $list = DB::table('picking_lists')->insertGetId(['created_at' => now()]);
        $accountId = DB::table('marketplace_accounts')->where('client_id', 'demo')->value('id');
        DB::table('marketplace_accounts')->where('id', $accountId)->update([
            'client_id' => '42', 'api_key' => Crypt::encryptString('ozon-token'),
        ]);
        $shipment = DB::table('shipments')->where('posting', '1701');
        $shipment->update(['status' => 'assigned', 'list_id' => $list]);
        $id = $shipment->value('id');
        Http::preventStrayRequests();
        return ['shipment_id' => $id, 'row_code' => "L{$list}-{$id}", 'picking_revision' => 0];
    }

    private function scans(): array
    {
        return [['barcode' => '2050000111111', 'mark' => self::MARK]];
    }

    private function event(array $row, string $event, array $scans = [], ?string $id = null)
    {
        return $this->postJson('/api/v1/tsd/events', $row + [
            'event' => $event, 'id' => $id ?? (string) Str::uuid(), 'scans' => $scans,
        ]);
    }
}
