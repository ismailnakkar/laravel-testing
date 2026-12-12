<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/** As an app's or a package's base test case: RefreshDatabase on every test, which a committed class uses again. */
abstract class DatabaseTestCase extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        // Through loadMigrationsFrom(), as the packages do: Testbench registers these paths only while nothing is
        // migrated, which UsesCommittedDatabase's BeforeClass hook must see to.
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }
}
