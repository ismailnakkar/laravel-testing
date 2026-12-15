<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/** Whole runs of a suite whose base test case isolates its database, each in a process of its own. */
class IsolatedRunTest extends TestCase
{
    /** An existing database: the run under Laravel's --parallel connects to it as it is. */
    private const string BASE = 'testing_laravel_testing';

    private const string SUITE = 'tests/Fixtures/Isolation/phpunit.xml';

    private string $record;

    protected function setUp(): void
    {
        parent::setUp();

        $this->record = (string) tempnam(sys_get_temp_dir(), 'isolation');
    }

    protected function tearDown(): void
    {
        unlink($this->record);

        parent::tearDown();
    }

    public function test_a_run_makes_a_database_named_for_its_process_before_the_first_app_and_drops_it_at_the_end(): void
    {
        $this->runSuite([])->throw();

        [$first, $second] = $this->records();
        $isolated = self::BASE.'_'.$first['pid'];

        $this->assertSame(['pid' => $first['pid'], 'database' => $isolated, 'environment' => $isolated], $first);
        $this->assertSame($first, $second, 'The second test case made a database of its own.');
        $this->assertFalse($this->exists($isolated), 'The run left its database behind.');
    }

    public function test_a_test_token_names_the_database(): void
    {
        $this->runSuite(['TEST_TOKEN' => 'shard-7'])->throw();

        $this->assertSame([self::BASE.'_shard7', self::BASE.'_shard7'], array_column($this->records(), 'database'));
        $this->assertFalse($this->exists(self::BASE.'_shard7'), 'The run left its database behind.');
    }

    public function test_laravels_parallel_workers_keep_the_databases_laravel_gives_them(): void
    {
        $this->runSuite(['LARAVEL_PARALLEL_TESTING' => '1', 'TEST_TOKEN' => '3'])->throw();

        $this->assertSame([self::BASE, self::BASE], array_column($this->records(), 'database'));
        $this->assertFalse($this->exists(self::BASE.'_3'), 'A parallel worker made a database beside Laravel\'s.');
    }

    public function test_laravels_parallel_workers_without_databases_get_one_each(): void
    {
        $this->runSuite(['LARAVEL_PARALLEL_TESTING' => '1', 'LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES' => '1', 'TEST_TOKEN' => '3'])->throw();

        $this->assertSame([self::BASE.'_3', self::BASE.'_3'], array_column($this->records(), 'database'));
        $this->assertFalse($this->exists(self::BASE.'_3'), 'The run left its database behind.');
    }

    public function test_a_run_on_a_database_outside_the_family_is_refused_before_it_makes_one(): void
    {
        $run = $this->runSuite(['DB_DATABASE' => 'laravel']);

        $this->assertTrue($run->failed());
        $this->assertStringContainsString('Refusing to run the test suite against `laravel`', $run->output());
        $this->assertSame([], $this->records());
        $this->assertSame(0, DB::scalar("select count(*) from information_schema.schemata where schema_name like 'laravel\\_%'"));
    }

    public function test_an_in_memory_sqlite_run_stays_as_it_is(): void
    {
        $this->runSuite(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'])->throw();

        $this->assertSame([':memory:', ':memory:'], array_column($this->records(), 'database'));
        $this->assertSame([':memory:', ':memory:'], array_column($this->records(), 'environment'));
    }

    public function test_a_run_on_a_driver_it_cannot_isolate_is_refused(): void
    {
        $run = $this->runSuite(['DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'testing']);

        $this->assertTrue($run->failed());
        $this->assertStringContainsString("the test connection's `pgsql` driver is neither", $run->output());
        $this->assertSame([], $this->records());
    }

    /** @param  array<string, string>  $environment  over the run's own: no token, no parallel run, the base database */
    private function runSuite(array $environment): ProcessResult
    {
        return Process::path(dirname(__DIR__))
            ->env([
                'DB_DATABASE' => self::BASE,
                'TEST_TOKEN' => false,
                'LARAVEL_PARALLEL_TESTING' => false,
                'LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES' => false,
                'ISOLATION_RECORD' => $this->record,
                ...$environment,
            ])
            ->run([PHP_BINARY, 'vendor/bin/phpunit', '--configuration', self::SUITE]);
    }

    /** @return list<array{pid: int, database: string, environment: string}> */
    private function records(): array
    {
        $records = [];

        foreach (file($this->record, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array{pid: int, database: string, environment: string} $record */
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $records[] = $record;
        }

        return $records;
    }

    private function exists(string $database): bool
    {
        return DB::scalar('select count(*) from information_schema.schemata where schema_name = ?', [$database]) > 0;
    }
}
