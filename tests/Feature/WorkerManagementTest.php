<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkerManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wms.demo' => true]);
        $this->seed();
        $this->actingAs(User::factory()->create(['role' => 'manager']));
    }

    public function test_worker_can_be_edited_and_terminal_access_follows_credential_changes(): void
    {
        $worker = ['name' => 'Кладовщик', 'email' => 'new-worker@example.com'];
        $this->postJson('/wms/workers', $worker)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/wms/workers', $worker + ['password' => 'initial-password'])->assertOk();
        $number = $this->postJson('/wms/lists', ['ids' => [1]])->assertOk()->json('number');
        $login = $this->postJson('/api/v1/tsd/login', ['email' => $worker['email'], 'password' => 'initial-password'])->assertOk();
        $id = $login->json('worker_id');
        $headers = ['Authorization' => 'Bearer '.$login->json('token')];
        $this->getJson('/wms/workspace')->assertJsonFragment($worker + ['id' => $id]);

        $worker['name'] = 'Новое имя';
        $this->putJson("/wms/workers/{$id}", $worker + ['password' => ''])->assertOk();
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertOk();
        $this->postJson('/api/v1/tsd/login', ['email' => $worker['email'], 'password' => 'initial-password'])
            ->assertOk()->assertJsonPath('worker', $worker['name']);
        $this->putJson("/wms/workers/{$id}", array_replace($worker, ['email' => 'worker@kidmag.local']))
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->putJson("/wms/workers/{$id}", $worker + ['password' => 'changed-password'])->assertOk();
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertUnauthorized();
        $this->postJson('/api/v1/tsd/login', ['email' => $worker['email'], 'password' => 'initial-password'])->assertUnauthorized();
        $credentials = ['email' => $worker['email'], 'password' => 'changed-password'];
        $token = $this->postJson('/api/v1/tsd/login', $credentials)->assertOk()->json('token');

        $worker['email'] = 'renamed-worker@example.com';
        $this->putJson("/wms/workers/{$id}", $worker)->assertOk();
        $this->getJson("/api/v1/tsd/lists/{$number}", ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->postJson('/api/v1/tsd/login', $credentials)->assertUnauthorized();
        $this->postJson('/api/v1/tsd/login', array_replace($credentials, ['email' => $worker['email']]))
            ->assertOk()->assertJsonPath('worker_id', $id);
    }

    public function test_worker_deletion_preserves_events_and_revokes_access(): void
    {
        $number = $this->postJson('/wms/lists', ['ids' => [1]])->assertOk()->json('number');
        $credentials = ['email' => 'worker@kidmag.local', 'password' => '12345678'];
        $login = $this->postJson('/api/v1/tsd/login', $credentials)->assertOk();
        $id = $login->json('worker_id');
        $headers = ['Authorization' => 'Bearer '.$login->json('token')];
        $event = ['id' => (string) Str::uuid(), 'shipment_id' => 1, 'row_code' => "L{$number}-1", 'event' => 'working'];
        $this->postJson('/api/v1/tsd/events', $event, $headers)->assertOk();

        $this->deleteJson("/wms/workers/{$id}")->assertOk();
        $this->getJson('/wms/workspace')->assertJsonCount(0, 'workers')->assertJsonPath('events.0.id', $event['id']);
        $this->assertDatabaseHas('picking_events', ['id' => $event['id'], 'worker_id' => $id]);
        $this->assertDatabaseMissing('terminal_tokens', ['user_id' => $id]);
        $this->getJson("/api/v1/tsd/lists/{$number}", $headers)->assertUnauthorized();
        $this->postJson('/api/v1/tsd/events', $event, $headers)->assertUnauthorized();
        $this->postJson('/api/v1/tsd/login', $credentials)->assertUnauthorized();
        $this->putJson("/wms/workers/{$id}", $credentials + ['name' => 'Кладовщик'])->assertNotFound();
        $this->postJson('/wms/workers', $credentials + ['name' => 'Кладовщик'])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_worker_routes_protect_manager_accounts_and_require_manager_access(): void
    {
        $manager = auth()->user();
        $worker = User::findOrFail(DB::table('users')->where('email', 'worker@kidmag.local')->value('id'));
        $fields = ['name' => 'Новое имя', 'email' => 'other@example.com'];
        $this->putJson("/wms/workers/{$manager->id}", $fields)->assertNotFound();
        $this->deleteJson("/wms/workers/{$manager->id}")->assertNotFound();

        $this->actingAs($worker);
        $this->putJson("/wms/workers/{$worker->id}", $fields)->assertForbidden();
        $this->deleteJson("/wms/workers/{$worker->id}")->assertForbidden();
    }
}
