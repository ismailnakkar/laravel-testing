<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    /** Hooked here, not setUp(): RefreshDatabase migrates inside setUp(), after this has run. */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $database = DB::connection()->getDatabaseName();

        // Not bare `testing`: an app's suite may own that schema, and this one runs migrate:fresh.
        if (! str_starts_with($database, 'testing_')) {
            $this->fail("Refusing to run: the test database is '{$database}', which does not start with 'testing_'.");
        }
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'AckfSECXIvnK5r28GVIWUAxmbBSjTsmF');
    }
}
