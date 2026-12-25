<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $storage = sys_get_temp_dir().'/kidmag-'.Str::uuid();
        File::ensureDirectoryExists($storage.'/app');
        File::ensureDirectoryExists($storage.'/logs');
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($storage));
    }
}
