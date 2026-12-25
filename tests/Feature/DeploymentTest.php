<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeploymentTest extends TestCase
{
    public function test_only_a_manager_can_queue_one_update_when_the_scheduler_is_running(): void
    {
        $storage = sys_get_temp_dir().'/kidmag-'.Str::uuid();
        $this->app->useStoragePath($storage);
        $directory = $storage.'/app/deployment';
        File::ensureDirectoryExists($directory);
        File::ensureDirectoryExists($storage.'/logs');
        touch($directory.'/lock');
        touch($directory.'/traffic.lock');
        config(['wms.git_updates' => true]);

        try {
            $this->postJson('/wms/deployment')->assertUnauthorized();
            $this->actingAs((new User)->forceFill(['role' => 'worker']))->postJson('/wms/deployment')->assertForbidden();

            $this->actingAs((new User)->forceFill(['role' => 'manager']));
            $this->getJson('/wms/deployment')->assertOk()->assertJson(['status' => 'idle', 'ready' => false]);
            $this->postJson('/wms/deployment')->assertServiceUnavailable();
            touch($directory.'/heartbeat');

            $this->postJson('/wms/deployment')->assertAccepted()->assertJson(['status' => 'queued']);
            $this->getJson('/wms/deployment')->assertOk()->assertJson(['status' => 'queued', 'ready' => true]);
            $this->postJson('/wms/deployment')->assertConflict();

            unlink($directory.'/request');
            file_put_contents($directory.'/status', 'running');
            $this->postJson('/wms/deployment')->assertConflict();

            $traffic = fopen($directory.'/traffic.lock', 'r+');
            flock($traffic, LOCK_EX);
            try {
                $this->getJson('/wms/deployment')->assertServiceUnavailable();
            } finally {
                fclose($traffic);
            }
        } finally {
            File::deleteDirectory($storage);
        }
    }

    public function test_deployment_routes_are_disabled_by_default(): void
    {
        config(['wms.git_updates' => false]);
        $this->actingAs((new User)->forceFill(['role' => 'manager']))->getJson('/wms/deployment')->assertNotFound();
    }
}
