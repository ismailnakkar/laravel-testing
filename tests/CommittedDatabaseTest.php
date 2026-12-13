<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use Testing\UsesCommittedDatabase;

class CommittedDatabaseTest extends DatabaseTestCase
{
    use UsesCommittedDatabase;

    /** Every test, as any one may come first after a transactional neighbour left the state migrated. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(Schema::hasTable('counters'), 'migrate:fresh built nothing: the package\'s migration paths were never registered.');
    }

    public function test_it_migrates_afresh_and_commits_outside_a_transaction(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('counters')->count());

        DB::table('counters')->insert(['name' => 'committed']);

        $this->assertSame(['committed'], $this->concurrently([
            fn () => DB::table('counters')->value('name'),
        ]));
    }

    /** The next transactional class reads this to migrate afresh over the committed rows. */
    public function test_it_leaves_the_database_unmigrated(): void
    {
        $this->assertFalse(RefreshDatabaseState::$migrated);
        $this->assertFalse(RefreshDatabaseState::$lazilyRefreshed);
    }

    public function test_workers_queue_on_a_locking_read_and_answer_in_order(): void
    {
        DB::table('counters')->insert(['name' => 'race']);

        $increment = fn () => DB::transaction(function (): int {
            $value = (int) DB::table('counters')->where('name', 'race')->lockForUpdate()->value('value');
            DB::table('counters')->where('name', 'race')->update(['value' => $value + 1]);

            return $value + 1;
        });

        $results = $this->concurrently([$increment, $increment, $increment]);

        sort($results);
        $this->assertSame([1, 2, 3], $results);
        $this->assertSame(3, DB::table('counters')->where('name', 'race')->value('value'));
    }

    public function test_a_worker_pauses_while_it_holds_the_lock(): void
    {
        DB::table('counters')->insert(['name' => 'race']);

        $locked = fn () => DB::transaction(function (): float {
            DB::table('counters')->where('name', 'race')->lockForUpdate()->value('value');

            return microtime(true);
        });

        [$first, $second] = $this->concurrently([$locked, $locked]);

        // The later worker takes the lock only after the earlier one commits, then pauses itself.
        $this->assertGreaterThanOrEqual(self::PAUSE_MICROSECONDS / 1_000_000, abs($first - $second));
    }

    public function test_without_a_pause_the_workers_time_themselves(): void
    {
        $this->assertSame(['one', 'two'], $this->concurrently([fn () => 'one', fn () => 'two'], pauseAfter: null));
    }

    public function test_snapshot_isolation_is_off_unless_asked(): void
    {
        $setting = fn () => DB::selectOne("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")?->Value;

        [$default] = $this->concurrently([$setting]);
        [$asked] = $this->concurrently([$setting], snapshotIsolation: true);

        $this->assertNotNull($default, 'This server has no innodb_snapshot_isolation: the suite needs MariaDB 11.6+.');
        $this->assertSame(['OFF', 'ON'], [$default, $asked]);
    }

    public function test_a_worker_that_throws_fails_the_test_with_its_error(): void
    {
        $this->assertWorkerFails(RuntimeException::class.': boom', fn () => throw new RuntimeException('boom'));
    }

    public function test_a_result_json_cannot_carry_fails_the_test_instead_of_running_on(): void
    {
        $this->assertWorkerFails(JsonException::class.': Inf and NaN cannot be JSON encoded', fn () => INF);
    }

    private function assertWorkerFails(string $error, callable $worker): void
    {
        try {
            $this->concurrently([$worker]);
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString($error, $failure->getMessage());

            return;
        }

        $this->fail('The worker\'s error did not fail the test.');
    }
}
