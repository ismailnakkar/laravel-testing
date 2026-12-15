<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Testing\TestDatabase;
use Testing\UnsafeTestDatabase;

class TestDatabaseTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function familyDatabases(): iterable
    {
        yield 'bare' => ['mariadb', 'testing'];
        yield 'numbered' => ['mysql', 'testing2'];
        yield 'suffixed' => ['mariadb', 'testing_ci'];
        yield 'SQLite in memory' => ['sqlite', ':memory:'];
        yield 'SQLite file' => ['sqlite', '/app/database/testing.sqlite'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherDatabases(): iterable
    {
        yield 'the app\'s' => ['mariadb', 'cuty_db'];
        yield 'a near miss' => ['mysql', 'test'];
        yield 'none' => ['mariadb', ''];
        yield 'the app\'s SQLite file' => ['sqlite', '/app/database/database.sqlite'];
        yield 'a family name in a SQLite file\'s folder' => ['sqlite', '/testing/database.sqlite'];
    }

    #[DataProvider('familyDatabases')]
    public function test_the_testing_family_is_safe(string $driver, string $database): void
    {
        TestDatabase::refuseUnsafe(['driver' => $driver, 'database' => $database]);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('otherDatabases')]
    public function test_any_other_database_is_refused(string $driver, string $database): void
    {
        $this->expectException(UnsafeTestDatabase::class);
        $this->expectExceptionMessageIsOrContains("Refusing to run the test suite against `{$database}`");

        TestDatabase::refuseUnsafe(['driver' => $driver, 'database' => $database]);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function test_only_the_process_that_made_it_drops_it(): void
    {
        $database = new TestDatabase($this->connection(), 'testing_laravel_testing_owned_'.getmypid(), (int) getmypid());
        $database->create();
        // A fork must not share this connection.
        DB::disconnect();

        try {
            $pid = pcntl_fork();

            if ($pid === 0) {
                try {
                    $database->dropFromOwner();
                } finally {
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }

            $this->assertGreaterThan(0, $pid, 'pcntl_fork failed');
            pcntl_waitpid($pid, $status);

            $this->assertTrue($this->exists($database->name), 'A fork dropped the database its parent made.');

            $database->dropFromOwner();

            $this->assertFalse($this->exists($database->name), 'The process that made the database did not drop it.');
        } finally {
            DB::statement("drop database if exists `{$database->name}`");
        }
    }

    public function test_a_database_left_behind_is_taken_over(): void
    {
        $database = new TestDatabase($this->connection(), 'testing_laravel_testing_left_'.getmypid(), (int) getmypid());

        try {
            $database->create();
            $database->create();

            $this->assertTrue($this->exists($database->name));
        } finally {
            $database->dropFromOwner();
        }
    }

    /** @return array<string, mixed> */
    private function connection(): array
    {
        return (array) config('database.connections.'.config('database.default'));
    }

    private function exists(string $database): bool
    {
        return DB::scalar('select count(*) from information_schema.schemata where schema_name = ?', [$database]) > 0;
    }
}
