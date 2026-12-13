<?php

declare(strict_types=1);

namespace Testing;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\BeforeClass;
use Throwable;

/**
 * Real commits, so forked workers race on shared rows: a class using this runs without RefreshDatabase's per-test
 * transaction and migrates afresh for every test. It brings RefreshDatabase itself; a base class may use that too, but
 * the class using this must not name both.
 */
trait UsesCommittedDatabase
{
    use RefreshDatabase;

    /** How long a worker may stay silent before it counts as hung and is killed. */
    private const int WORKER_TIMEOUT_SECONDS = 15;

    /** How long a worker holds the lock its $pauseAfter query took, so the others reach it while it is held. */
    private const int PAUSE_MICROSECONDS = 150_000;

    private const string RELEASE = "go\n";

    /**
     * The class before may have left RefreshDatabase's state migrated: Testbench registers a package's migration paths
     * only while nothing is migrated, so the first test's migrate:fresh would build nothing. Nothing here marks it
     * migrated again, so the next transactional class migrates afresh over the rows this one committed.
     */
    #[BeforeClass]
    public static function forgetMigratedDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$lazilyRefreshed = false;
    }

    /** RefreshDatabase's own hook, without its transaction: through migrateDatabases(), so seeders and overrides run. */
    protected function refreshTestDatabase(): void
    {
        $this->migrateDatabases();
    }

    /**
     * Runs each worker in its own forked process, released together. Each pauses after its first query containing
     * $pauseAfter, a locking read by default, so the others reach the same lock while it is held (null: the workers
     * time themselves). $snapshotIsolation sets MariaDB's innodb_snapshot_isolation for the workers; it is off unless
     * asked, as it turns a lost race into error 1020, which DB::transaction() retries, masking a lock gap.
     *
     * @param  array<int, callable(): mixed>  $workers
     * @return array<int, mixed> each worker's JSON-encodable result, in order
     */
    protected function concurrently(array $workers, ?string $pauseAfter = 'for update', bool $snapshotIsolation = false): array
    {
        // Forked children must not share this connection.
        DB::disconnect();
        $children = [];

        foreach ($workers as $worker) {
            [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
                ?: $this->fail('No socket pair for a worker.');
            $pid = pcntl_fork();

            if ($pid === 0) {
                try {
                    fclose($parent);
                    // EOF means the parent failed before the release: the test is over, so the worker must not run.
                    if (fgets($child) === self::RELEASE) {
                        fwrite($child, self::answer($worker, $pauseAfter, $snapshotIsolation));
                    }

                    fclose($child);
                } finally {
                    // Never exit() or return: that would run the suite's shutdown functions and destructors (one may
                    // drop the test database) or go on running tests in this copy of the process.
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }

            fclose($child);
            $this->assertGreaterThan(0, $pid, 'pcntl_fork failed');
            $children[] = [$pid, $parent];
        }

        foreach ($children as [$pid, $socket]) {
            fwrite($socket, self::RELEASE);
            stream_set_timeout($socket, self::WORKER_TIMEOUT_SECONDS);
        }

        $lines = [];

        // Every answer first: an assertion below must never leave a hung worker.
        foreach ($children as [$pid, $socket]) {
            $lines[$pid] = fgets($socket);
            fclose($socket);

            // Hung: kill it, or pcntl_waitpid() blocks and its open transaction stalls the next migrate:fresh.
            if ($lines[$pid] === false) {
                posix_kill($pid, SIGKILL);
            }
        }

        $results = [];

        foreach ($lines as $pid => $line) {
            pcntl_waitpid($pid, $status);
            $message = json_decode((string) $line, true);
            $this->assertIsArray($message, 'A worker hung past '.self::WORKER_TIMEOUT_SECONDS.'s or died without answering.');
            $this->assertArrayHasKey('result', $message, $message['error'] ?? '');
            $results[] = $message['result'];
        }

        return $results;
    }

    /** The worker's one JSON line: its result, or the error it threw (an unencodable result included). */
    private static function answer(callable $worker, ?string $pauseAfter, bool $snapshotIsolation): string
    {
        try {
            DB::purge();

            // MariaDB 11.6+ only: MySQL and older MariaDB lack the variable, and other drivers have no SHOW VARIABLES.
            if (in_array(DB::getDriverName(), ['mariadb', 'mysql'], true)
                && DB::select("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'") !== []) {
                DB::statement('SET SESSION innodb_snapshot_isolation = '.(int) $snapshotIsolation);
            }

            $paused = false;

            DB::listen(function (QueryExecuted $query) use (&$paused, $pauseAfter): void {
                if (! $paused && $pauseAfter !== null && str_contains($query->sql, $pauseAfter)) {
                    $paused = true;
                    usleep(self::PAUSE_MICROSECONDS);
                }
            });

            return json_encode(['result' => $worker()], JSON_THROW_ON_ERROR)."\n";
        } catch (Throwable $e) {
            return json_encode(['error' => $e::class.': '.$e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
        }
    }
}
