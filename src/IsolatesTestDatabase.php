<?php

declare(strict_types=1);

namespace Testing;

use Illuminate\Foundation\Application;

/**
 * A database per test process, so two runs on one server never migrate over each other: `<name>_<pid>` beside the
 * configured one, made before the first test app boots and dropped when the process ends. Every test app is refused on
 * a database outside the `testing` family, which RefreshDatabase's migrate:fresh would empty. For the app's base test
 * case, where Laravel's createApplication() runs.
 */
trait IsolatesTestDatabase
{
    public function createApplication(): Application
    {
        TestDatabase::prepare(fn (): Application => parent::createApplication());

        $app = parent::createApplication();

        TestDatabase::check($app);

        return $app;
    }
}
