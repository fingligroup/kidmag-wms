<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ListDeletionAndMarkingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wms.demo' => true]);
        $this->seed();
        $this->actingAs(User::factory()->create(['role' => 'manager']));
    }

    public function test_deletion_releases_orders_and_the_terminal_detects_the_removed_list(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1, 2]])->assertOk()->json('number');
        $this->getJson('/wms/workspace')->assertJsonPath('lists.0.can_delete', true);
        $this->deleteJson('/wms/lists/'.$number)->assertOk();
        $this->getJson('/wms/workspace')->assertJsonCount(0, 'lists');
        $this->assertDatabaseHas('shipments', ['id' => 1, 'status' => 'new', 'list_id' => null]);
        $this->assertDatabaseHas('shipments', ['id' => 2, 'status' => 'new', 'list_id' => null]);
        $this->postJson('/wms/lists', ['ids' => [1, 2]])->assertOk();
        $token = $this->terminalToken();
        $this->getJson("/api/v1/tsd/lists/{$number}", ['Authorization' => 'Bearer '.$token])->assertStatus(410);
        $this->postJson('/api/v1/tsd/events', [
            'id' => Str::uuid()->toString(), 'shipment_id' => 1, 'row_code' => "L{$number}-1", 'event' => 'working',
        ], ['Authorization' => 'Bearer '.$token])->assertConflict();
    }

    public function test_a_list_with_started_orders_cannot_be_deleted(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1, 2]])->assertOk()->json('number');
        $this->postJson('/api/v1/tsd/events', [
            'id' => Str::uuid()->toString(), 'shipment_id' => 1, 'row_code' => "L{$number}-1", 'event' => 'working',
        ], ['Authorization' => 'Bearer '.$this->terminalToken()])->assertOk();
        $this->getJson('/wms/workspace')->assertJsonPath('lists.0.can_delete', false);
        $this->deleteJson('/wms/lists/'.$number)->assertConflict();
        $this->assertDatabaseHas('picking_lists', ['id' => $number, 'deleted_at' => null]);
        $this->assertDatabaseHas('shipments', ['id' => 2, 'list_id' => $number, 'status' => 'assigned']);
    }

    public function test_marking_keys_are_independent_encrypted_and_omitted_from_responses(): void
    {
        $first = ['inn' => '0123456789', 'name' => 'ООО Первое', 'api_key' => 'first-secret'];
        $second = ['inn' => '1123456789', 'name' => 'ООО Второе', 'api_key' => 'second-secret'];
        $this->postJson('/wms/marking-accounts', $first)->assertOk();
        $this->postJson('/wms/marking-accounts', $second)->assertOk();
        $this->postJson('/wms/marking-accounts', $first)->assertUnprocessable();
        $firstAccount = DB::table('marking_accounts')->where('inn', $first['inn']);
        $this->assertSame('first-secret', Crypt::decryptString($firstAccount->value('api_key')));
        $url = '/wms/marking-accounts/'.$firstAccount->value('id');
        $this->putJson($url, ['inn' => $first['inn'], 'name' => 'Новое название'])->assertOk();
        $this->assertSame('first-secret', Crypt::decryptString($firstAccount->value('api_key')));
        $this->putJson($url, array_replace($first, ['api_key' => 'new-secret']))->assertOk();
        $this->assertSame('new-secret', Crypt::decryptString($firstAccount->value('api_key')));
        $this->getJson('/wms/workspace')->assertJsonCount(2, 'marking_accounts')
            ->assertJsonMissingPath('marking_accounts.0.api_key')->assertDontSee('new-secret')->assertDontSee('second-secret');
    }

    public function test_manager_can_reveal_and_delete_a_marking_account_after_unlinking_ozon(): void
    {
        $inn = '012345678901';
        $key = 'marking-account-test-key';
        $manager = auth()->user();
        $this->postJson('/wms/marking-accounts', ['inn' => $inn, 'name' => 'ИП Тест', 'api_key' => $key])->assertOk();
        $id = DB::table('marking_accounts')->where('inn', $inn)->value('id');
        $url = "/wms/marking-accounts/{$id}";

        $result = $this->getJson($url.'/key')->assertOk()->assertExactJson(['api_key' => $key]);
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->actingAs(User::factory()->create(['role' => 'worker']));
        $this->getJson($url.'/key')->assertForbidden()->assertDontSee($key);
        $this->deleteJson($url)->assertForbidden();
        $this->actingAs($manager);

        $ozon = DB::table('marketplace_accounts')->where('client_id', 'demo')->first();
        $fields = ['name' => $ozon->name, 'client_id' => $ozon->client_id, 'entity' => $ozon->entity];
        $this->putJson('/wms/accounts/'.$ozon->id, $fields + ['marking_inn' => $inn])->assertOk();
        $this->deleteJson($url)->assertConflict();
        $this->assertDatabaseHas('marking_accounts', ['id' => $id]);
        $this->putJson('/wms/accounts/'.$ozon->id, $fields + ['marking_inn' => null])->assertOk();

        $this->deleteJson($url)->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->getJson($url.'/key')->assertNotFound();
        $this->assertDatabaseMissing('marking_accounts', ['id' => $id]);
    }

    public function test_marking_connection_checks_the_saved_token_for_the_selected_inn(): void
    {
        $inn = '012345678901';
        $token = 'saved-test-token';
        $id = DB::table('marking_accounts')->insertGetId([
            'inn' => $inn, 'name' => 'ИП Тест', 'api_key' => Crypt::encryptString($token),
        ]);
        $endpoint = config('wms.true_api_url').'/participants?inns='.$inn;
        Http::preventStrayRequests();
        Http::fake([$endpoint => Http::sequence()
            ->push(['inn' => $inn, 'statusInn' => 'REGISTERED'])
            ->push(['inn' => $inn, 'is_registered' => true])
            ->push(['error_message' => 'Отклонён токен '.$token, 'requestId' => 'test-123'], 401)
            ->push('<h1>Bad Gateway</h1>', 502, ['Content-Type' => 'text/html'])
            ->pushFailedConnection('cURL error 28: Operation timed out')]);

        $url = "/wms/marking-accounts/{$id}/check-connection";
        $result = $this->postJson($url)->assertOk()->assertJsonPath('connected', true);
        $this->assertStringContainsString('GET '.$endpoint, $result->json('request'));
        $this->assertStringContainsString("Authorization: Bearer {$token}\n", $result->json('request'));
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->assertStringContainsString('HTTP 200', $result->json('response'));
        $this->assertStringContainsString('"statusInn":"REGISTERED"', $result->json('response'));
        $this->postJson($url)->assertOk()->assertJsonPath('connected', false)
            ->assertJsonPath('log.0', 'True API вернул только общедоступные сведения. Проверьте токен и ИНН организации.');
        $result = $this->postJson($url)->assertOk()->assertJsonPath('connected', false)
            ->assertJsonPath('log.0', 'Отклонён токен [скрыто]');
        $this->assertStringContainsString("Authorization: Bearer {$token}\n", $result->json('request'));
        $this->assertStringContainsString('HTTP 401', $result->json('response'));
        $this->assertStringContainsString('"requestId":"test-123"', $result->json('response'));
        $this->assertStringContainsString('[скрыто]', $result->json('response'));
        $this->assertStringNotContainsString($token, $result->json('response'));
        $this->postJson($url)->assertOk()->assertJsonPath('connected', false)
            ->assertJsonPath('response', "HTTP 502\nContent-Type: text/html\n\n<h1>Bad Gateway</h1>");
        $this->postJson($url)->assertOk()->assertJsonPath('connected', false)
            ->assertJsonMissingPath('response')->assertJsonPath('log.1', 'cURL error 28: Operation timed out');

        Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === $endpoint
            && $request->hasHeader('Authorization', 'Bearer '.$token));
        $this->actingAs(User::factory()->create(['role' => 'worker']))->postJson($url)->assertForbidden()->assertDontSee($token);
    }

    public function test_marking_settings_save_twelve_digit_inn_as_a_string(): void
    {
        $account = ['inn' => '012345678901', 'name' => 'ИП Тест', 'api_key' => 'test-key'];
        foreach (['01234567890', '0123456789012', '01234567890A'] as $invalid) {
            $this->postJson('/wms/marking-accounts', array_replace($account, ['inn' => $invalid]))
                ->assertUnprocessable()->assertJsonValidationErrors('inn');
        }

        $this->postJson('/wms/marking-accounts', $account)->assertOk();
        $this->postJson('/wms/marking-accounts', $account)->assertUnprocessable()->assertJsonValidationErrors('inn');
        $this->assertSame($account['inn'], DB::table('marking_accounts')->value('inn'));
        $url = '/wms/marking-accounts/'.DB::table('marking_accounts')->value('id');
        $this->putJson($url, ['inn' => $account['inn'], 'name' => 'ИП Обновлён'])->assertOk();
        $this->getJson('/wms/workspace')->assertJsonPath('marking_accounts.0.inn', $account['inn'])
            ->assertJsonPath('marking_accounts.0.name', 'ИП Обновлён');
    }

    public function test_terminal_receives_product_card_details_from_the_issued_sheet(): void
    {
        DB::table('shipments')->where('id', 1)->update(['order_number' => '1700-01']);
        $number = $this->postJson('/wms/lists', ['ids' => [1]])->assertOk()->json('number');
        DB::table('marketplace_accounts')->where('id', 1)->update(['name' => 'Кабинет переименован']);

        $this->getJson("/api/v1/tsd/lists/{$number}", ['Authorization' => 'Bearer '.$this->terminalToken()])
            ->assertOk()
            ->assertJsonPath('rows.0.account', 'Демо Ozon')
            ->assertJsonPath('rows.0.entity', 'ООО «Пример А»')
            ->assertJsonPath('rows.0.order_number', '1700-01')
            ->assertJsonPath('rows.0.products.0.oneArticle', '222222')
            ->assertJsonPath('rows.0.products.0.article', '111111')
            ->assertJsonPath('rows.0.products.0.photo', '/bicycle.svg');
    }

    public function test_manager_can_reset_a_row_and_stale_terminal_events_are_rejected(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1]])->assertOk()->json('number');
        $headers = ['Authorization' => 'Bearer '.$this->terminalToken()];
        $working = [
            'id' => Str::uuid()->toString(), 'shipment_id' => 1, 'row_code' => "L{$number}-1",
            'event' => 'working', 'picking_revision' => 0,
        ];
        $this->postJson('/api/v1/tsd/events', $working, $headers)->assertOk();
        $this->getJson('/wms/workspace')->assertJsonPath('lists.0.rows.0.can_edit_status', true);
        $url = "/wms/lists/{$number}/rows/1/status";
        $reset = ['status' => 'assigned', 'picking_revision' => 0, 'current_status' => 'working'];
        $this->putJson($url, $reset)->assertOk()->assertJson(['status' => 'assigned', 'picking_revision' => 1]);
        $this->putJson($url, $reset)->assertConflict();
        $this->postJson('/api/v1/tsd/events', $working, $headers)->assertConflict();
        $this->postJson('/api/v1/tsd/events', array_replace($working, [
            'id' => Str::uuid()->toString(), 'event' => 'complete',
            'scans' => [['barcode' => '2050000111111', 'mark' => '010205000011111121DEMO']],
        ]), $headers)->assertConflict();
        $this->getJson('/wms/workspace')->assertJsonPath('lists.0.can_delete', true);
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertOk()
            ->assertJsonPath('rows.0.status', 'assigned')->assertJsonPath('rows.0.picking_revision', 1);
        $this->postJson('/api/v1/tsd/events', array_replace($working, [
            'id' => Str::uuid()->toString(), 'picking_revision' => 1,
        ]), $headers)->assertOk();
        $this->putJson($url, ['status' => 'new', 'picking_revision' => 1, 'current_status' => 'working'])->assertOk();
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertOk()->assertJsonCount(0, 'rows');
        $this->getJson('/wms/workspace')->assertJsonPath('lists.0.rows.0.status', 'withdrawn')
            ->assertJsonPath('lists.0.rows.0.can_edit_status', true);
        $this->assertDatabaseHas('shipments', ['id' => 1, 'list_id' => null, 'status' => 'new']);
    }

    public function test_manager_cannot_reset_a_completed_or_canceled_shipment(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1, 2]])->assertOk()->json('number');
        foreach ([1 => 'done', 2 => 'canceled'] as $id => $status) {
            DB::table('shipments')->where('id', $id)->update(['status' => $status]);
            $this->putJson("/wms/lists/{$number}/rows/{$id}/status", [
                'status' => 'assigned', 'picking_revision' => 0, 'current_status' => $status,
            ])->assertConflict();
        }
        $this->deleteJson("/wms/lists/{$number}")->assertConflict();
    }

    public function test_manager_can_reset_a_test_assembly_restore_a_withdrawn_row_and_delete_the_list(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1, 2]])->assertOk()->json('number');
        $headers = ['Authorization' => 'Bearer '.$this->terminalToken()];
        $this->postJson('/api/v1/tsd/events', [
            'id' => Str::uuid()->toString(), 'shipment_id' => 1, 'row_code' => "L{$number}-1",
            'event' => 'complete', 'picking_revision' => 0,
            'scans' => [['barcode' => '2050000111111', 'mark' => '010205000011111121DEMO']],
        ], $headers)->assertOk()->assertJsonPath('status', 'simulated');
        DB::table('shipments')->where('id', 1)->update(['external_status' => 'awaiting_deliver']);
        $this->putJson("/wms/lists/{$number}/rows/2/status", [
            'status' => 'new', 'picking_revision' => 0, 'current_status' => 'assigned',
        ])->assertOk();
        $this->getJson('/wms/workspace')
            ->assertJsonPath('lists.0.rows.0.status', 'simulated')
            ->assertJsonPath('lists.0.rows.0.can_edit_status', true)
            ->assertJsonPath('lists.0.rows.1.status', 'withdrawn')
            ->assertJsonPath('lists.0.rows.1.can_edit_status', true)
            ->assertJsonPath('lists.0.can_delete', true);

        $this->putJson("/wms/lists/{$number}/rows/1/status", [
            'status' => 'assigned', 'picking_revision' => 0, 'current_status' => 'simulated',
        ])->assertOk()->assertJsonPath('picking_revision', 1);
        $this->putJson("/wms/lists/{$number}/rows/2/status", [
            'status' => 'assigned', 'picking_revision' => 1, 'current_status' => 'withdrawn',
        ])->assertOk()->assertJsonPath('picking_revision', 2);
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.1.status', 'assigned')->assertJsonPath('rows.1.picking_revision', 2);

        $this->deleteJson("/wms/lists/{$number}")->assertOk();
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertStatus(410);
        $this->assertDatabaseHas('shipments', ['id' => 1, 'list_id' => null, 'status' => 'new']);
        $this->assertDatabaseHas('shipments', ['id' => 2, 'list_id' => null, 'status' => 'new']);
    }

    public function test_deleting_a_test_list_keeps_a_withdrawn_order_on_its_new_list(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1, 2]])->assertOk()->json('number');
        DB::table('shipments')->where('id', 1)->update(['status' => 'simulated']);
        $url = "/wms/lists/{$number}/rows/2/status";
        $this->putJson($url, ['status' => 'new', 'picking_revision' => 0, 'current_status' => 'assigned'])->assertOk();
        $other = $this->postJson('/wms/lists', ['ids' => [2]])->assertOk()->json('number');
        $this->getJson('/wms/workspace')->assertJsonPath('lists.1.rows.1.can_edit_status', false);
        $this->putJson($url, ['status' => 'assigned', 'picking_revision' => 1, 'current_status' => 'withdrawn'])->assertConflict();

        $this->deleteJson("/wms/lists/{$number}")->assertOk();
        $this->assertDatabaseHas('shipments', ['id' => 1, 'list_id' => null, 'status' => 'new']);
        $this->assertDatabaseHas('shipments', ['id' => 2, 'list_id' => $other, 'status' => 'assigned']);
    }

    private function terminalToken(): string
    {
        return $this->postJson('/api/v1/tsd/login', ['email' => 'worker@kidmag.local', 'password' => '12345678'])
            ->assertOk()->json('token');
    }
}
