<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/**
 * The neighbour a committed class runs beside. Testbench resets RefreshDatabase's state after every other test of a
 * class, so with an odd number of tests it leaves the state migrated, as an app's transactional class always does.
 */
class TransactionalTest extends DatabaseTestCase
{
    public function test_it_runs_in_a_transaction_over_the_migrated_tables(): void
    {
        DB::table('counters')->insert(['name' => 'transactional']);

        $this->assertTrue(RefreshDatabaseState::$migrated);
        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame(1, DB::table('counters')->count());
    }

    public function test_its_rows_roll_back(): void
    {
        $this->assertSame(0, DB::table('counters')->count());
    }

    public function test_it_reads_the_migrated_tables_again(): void
    {
        $this->assertSame(0, DB::table('counters')->count());
    }
}
