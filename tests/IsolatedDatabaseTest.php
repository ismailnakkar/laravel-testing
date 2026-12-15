<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Testing\IsolatesTestDatabase;
use Testing\TestDatabase;
use Testing\UnsafeTestDatabase;

/** A base test case using it, in a process that runs other classes too: they all land on this process's database. */
class IsolatedDatabaseTest extends DatabaseTestCase
{
    use IsolatesTestDatabase;

    public function test_the_app_runs_on_the_database_this_process_made_and_wrote_to_the_environment(): void
    {
        $database = (string) DB::scalar('select database()');

        $this->assertMatchesRegularExpression('/^testing_\w+_'.getmypid().'$/', $database);
        $this->assertSame($database, getenv('DB_DATABASE'));
        $this->assertSame($database, $_ENV['DB_DATABASE']);
        $this->assertSame($database, $_SERVER['DB_DATABASE']);
        $this->assertTrue(Schema::hasTable('counters'), 'RefreshDatabase migrated another database.');
    }

    public function test_an_app_reading_another_database_is_refused(): void
    {
        $key = 'database.connections.'.config('database.default').'.database';
        $isolated = config($key);
        config([$key => 'testing_elsewhere']);

        try {
            $this->expectException(UnsafeTestDatabase::class);
            $this->expectExceptionMessageIsOrContains("reads `testing_elsewhere`, not `{$isolated}`");

            TestDatabase::check($this->app ?? $this->fail('No app.'));
        } finally {
            config([$key => $isolated]);
        }
    }
}
