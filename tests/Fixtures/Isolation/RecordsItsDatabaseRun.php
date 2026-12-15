<?php

declare(strict_types=1);

namespace Testing\Tests\Fixtures\Isolation;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Testing\IsolatesTestDatabase;

/**
 * Writes, per test, the process and the database its app is connected to into the file ISOLATION_RECORD names. On
 * Testbench itself: the trait is the only guard.
 */
class RecordsItsDatabaseRun extends TestCase
{
    use IsolatesTestDatabase;

    public function test_once(): void
    {
        $this->record();
    }

    public function test_twice(): void
    {
        $this->record();
    }

    private function record(): void
    {
        file_put_contents((string) getenv('ISOLATION_RECORD'), json_encode([
            'pid' => getmypid(),
            'database' => DB::getDriverName() === 'sqlite' ? DB::getDatabaseName() : DB::scalar('select database()'),
            'environment' => getenv('DB_DATABASE'),
        ])."\n", FILE_APPEND);

        $this->addToAssertionCount(1);
    }
}
