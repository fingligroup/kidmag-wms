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
    private const URL = 'https://api-seller.ozon.ru';
    private const INN = '123456789012';

    public function test_deferred_row_can_be_resumed_and_test_completion_prints_without_ozon_writes(): void
    {
        $row = $this->assignedRow();
        $this->fakeOwner();
        Http::fake([self::URL.'/v3/posting/fbs/get' => Http::response(['result' => ['status' => 'awaiting_packaging']])]);

        $this->event($row, 'deferred')->assertOk()->assertJsonPath('status', 'deferred');
        $this->event($row, 'working')->assertOk()->assertJsonPath('status', 'working');
        $this->postJson('/api/v1/tsd/marking/check', $row + ['unit' => 0, 'mark' => self::CIS])
            ->assertOk()->assertJsonPath('marking_message', "Юрлицо отправления — ООО «Пример А» (ИНН 123456789012).\n"
                .'«Честный ЗНАК» (HTTP 200): владелец подтверждён — ООО «Пример А» (ИНН 123456789012).');
        $this->event($row, 'complete', $this->scans())->assertOk()->assertJson([
            'status' => 'simulated', 'marks_verified' => true,
        ]);
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJson(['state' => 'test', 'posting' => '1701']);
        $entry = json_decode(trim(file_get_contents(storage_path('logs/marketplace-test.log'))), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(self::CIS."\x1d91ABC", $entry['request']['body']['products'][0]['exemplars'][0]['marks'][0]['mark']);
        Http::assertNotSent(fn ($request) => $request->url() === self::URL.'/v6/fbs/posting/product/exemplar/set');
    }

    public function test_another_owner_blocks_completion_and_printing(): void
    {
        $row = $this->assignedRow();
        $this->fakeOwner('9999999999');
        Http::fake([self::URL.'/v3/posting/fbs/get' => Http::response(['result' => ['status' => 'awaiting_packaging']])]);

        $this->postJson('/api/v1/tsd/marking/check', $row + ['unit' => 0, 'mark' => self::CIS])
            ->assertUnprocessable()->assertJsonPath('message', "Юрлицо отправления — ООО «Пример А» (ИНН 123456789012).\n"
                .'«Честный ЗНАК» (HTTP 200): единица №1. Владелец кода — ООО «Другой владелец» (ИНН 9999999999). ИНН не совпадает.');
        $this->event($row, 'complete', $this->scans())->assertUnprocessable();
        $this->postJson('/api/v1/tsd/labels', $row)->assertConflict();
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'assigned']);
    }

    public function test_terminal_receives_the_true_api_status_and_reason_without_credentials_or_scan_data(): void
    {
        $row = $this->assignedRow();
        $endpoint = config('wms.true_api_url').'/cises/info';
        Http::fake([$endpoint => Http::sequence()
            ->push(['error_message' => 'Токен не действителен. Необходимо получить новый токен аутентификации'], 401)
            ->push(['error_message' => 'Отсутствует действующий договор по ТГ. test-token '.self::CIS], 403)]);
        $scan = $row + ['unit' => 0, 'mark' => self::CIS];
        $expected = "Юрлицо отправления — ООО «Пример А» (ИНН 123456789012).\n";

        $this->postJson('/api/v1/tsd/marking/check', $scan)->assertUnprocessable()
            ->assertJsonPath('message', $expected.'«Честный ЗНАК» (HTTP 401): Токен не действителен. Необходимо получить новый токен аутентификации');
        $this->postJson('/api/v1/tsd/marking/check', $scan)->assertUnprocessable()
            ->assertJsonPath('message', $expected.'«Честный ЗНАК» (HTTP 403): Отсутствует действующий договор по ТГ. [скрыто] [скрыто]');
    }

    public function test_order_entity_resolves_the_true_api_organization_without_a_manual_link(): void
    {
        $row = $this->assignedRow();
        $cabinet = DB::table('marketplace_accounts')->where('client_id', '42');
        $cabinet->update(['marking_inn' => null]);
        DB::table('marking_accounts')->where('inn', self::INN)->update(['name' => 'ооо  "пример а"']);
        $this->fakeOwner(single: true);
        $scan = $row + ['unit' => 0, 'mark' => self::CIS];
        $this->postJson('/api/v1/tsd/marking/check', $scan)->assertOk();

        $listId = DB::table('shipments')->where('id', $row['shipment_id'])->value('list_id');
        DB::table('picking_lists')->where('id', $listId)->update([
            'snapshot' => json_encode([['id' => $row['shipment_id'], 'entity' => 'ООО «Пример А»']], JSON_THROW_ON_ERROR),
        ]);
        $cabinet->update(['entity' => 'ООО Другой кабинет']);
        Http::fake([self::URL.'/v3/posting/fbs/get' => Http::response(['result' => ['status' => 'awaiting_packaging']])]);
        $this->event($row, 'complete', $this->scans())->assertOk()->assertJsonPath('status', 'simulated');
    }

    public function test_one_saved_token_is_not_used_for_an_unmatched_order_entity(): void
    {
        $row = $this->assignedRow();
        DB::table('marketplace_accounts')->where('client_id', '42')->update(['marking_inn' => null]);
        $this->postJson('/api/v1/tsd/marking/check', $row + ['unit' => 0, 'mark' => self::CIS])
            ->assertUnprocessable()->assertJsonPath('message',
                'В настройках «Честного ЗНАКа» нет записи для ООО «Пример А». Проверьте название или выберите юрлицо по ИНН в кабинете Ozon.');
    }

    public function test_live_completion_submits_exemplars_and_reuses_the_label_task_until_cancellation(): void
    {
        $row = $this->assignedRow();
        app(Marketplace::class)->setTestMode(false);
        $this->fakeOwner();
        $shipment = DB::table('shipments')->where('id', $row['shipment_id']);
        $products = json_decode($shipment->value('products'), true, flags: JSON_THROW_ON_ERROR);
        $products[0]['gtin'] = '';
        $products[0]['marked'] = null;
        $shipment->update(['products' => json_encode($products, JSON_THROW_ON_ERROR)]);
        $productId = $products[0]['id'];
        Http::fake([
            self::URL.'/v3/posting/fbs/get' => Http::sequence()
                ->push(['result' => ['status' => 'awaiting_packaging']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'awaiting_deliver']])
                ->push(['result' => ['status' => 'cancelled']]),
            self::URL.'/v6/fbs/posting/product/exemplar/create-or-get' => Http::response([
                'products' => [['product_id' => $productId, 'exemplars' => [['exemplar_id' => 42, 'marks' => []]]]],
            ]),
            self::URL.'/v6/fbs/posting/product/exemplar/set' => Http::response(),
            self::URL.'/v5/fbs/posting/product/exemplar/status' => Http::response(['status' => 'ship_available']),
            self::URL.'/v4/posting/fbs/ship' => Http::response(['result' => ['1701']]),
            self::URL.'/v3/posting/fbs/package-label/create' => Http::sequence()->push([
                'tasks' => [['task_id' => 90, 'task_type' => 'big_label']],
            ]),
            self::URL.'/v2/posting/fbs/package-label/get' => Http::sequence()
                ->push(['status' => ['code' => 'pending']])
                ->push(['status' => ['code' => 'completed'], 'file_url' => 'https://example.test/label.pdf'])
                ->push(['status' => ['code' => 'completed'], 'file_url' => 'https://example.test/label.pdf']),
        ]);

        $this->event($row, 'complete', [['barcode' => '2050000111111']])
            ->assertUnprocessable()->assertJsonPath('message', 'Отсканируйте Data Matrix с GTIN товара.');
        $this->event($row, 'complete', [['barcode' => '2050000111111', 'mark' => '012121SERIAL']])
            ->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseHas('shipments', ['id' => $row['shipment_id'], 'status' => 'assigned', 'issue' => null]);

        $this->postJson('/api/v1/tsd/marking/check', $row + ['unit' => 0, 'mark' => self::CIS])->assertOk();
        $eventId = (string) Str::uuid();
        $this->event($row, 'complete', $this->scans(), $eventId)->assertOk()->assertJsonPath('status', 'done');
        $this->event($row, 'complete', $this->scans(), $eventId)->assertOk()->assertJsonPath('status', 'done');
        Http::assertSent(fn ($request) => $request->url() === self::URL.'/v6/fbs/posting/product/exemplar/set'
            && $request['products'][0]['exemplars'][0] === [
                'exemplar_id' => 42, 'marks' => [['mark' => self::CIS."\x1d91ABC", 'mark_type' => 'mandatory_mark']],
            ]);
        Http::assertSent(fn ($request) => $request->url() === self::URL.'/v4/posting/fbs/ship');
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson('/api/v1/tsd/labels', $row)->assertOk()->assertJsonPath('pdf_url', 'https://example.test/label.pdf');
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
        DB::table('marking_accounts')->insert(['inn' => self::INN, 'name' => 'Поставщик', 'api_key' => Crypt::encryptString('test-token')]);
        DB::table('marketplace_accounts')->where('id', $accountId)->update([
            'client_id' => '42', 'api_key' => Crypt::encryptString('ozon-token'), 'marking_inn' => self::INN,
        ]);
        $shipment = DB::table('shipments')->where('posting', '1701');
        $shipment->update(['status' => 'assigned', 'list_id' => $list]);
        $id = $shipment->value('id');
        Http::preventStrayRequests();
        return ['shipment_id' => $id, 'row_code' => "L{$list}-{$id}", 'picking_revision' => 0];
    }

    private function fakeOwner(string $inn = self::INN, bool $single = false): void
    {
        Http::fake([config('wms.true_api_url').'/cises/info' => function ($request) use ($inn, $single) {
            $this->assertSame([self::CIS], $request->data());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-token'));
            $entry = ['cisInfo' => [
                'requestedCis' => self::CIS, 'cis' => self::CIS, 'ownerInn' => $inn,
                'ownerName' => $inn === self::INN ? 'ООО «Пример А»' : 'ООО «Другой владелец»',
            ]];
            return Http::response($single ? $entry : [$entry]);
        }]);
    }

    private function scans(): array
    {
        return [['barcode' => '2050000111111', 'mark' => self::CIS."\x1d91ABC"]];
    }

    private function event(array $row, string $event, array $scans = [], ?string $id = null)
    {
        return $this->postJson('/api/v1/tsd/events', $row + [
            'event' => $event, 'id' => $id ?? (string) Str::uuid(), 'scans' => $scans,
        ]);
    }
}
