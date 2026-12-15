<?php

declare(strict_types=1);

namespace Testing;

use RuntimeException;

/** IsolatesTestDatabase refuses to run tests where RefreshDatabase's migrate:fresh could drop what it must not. */
final class UnsafeTestDatabase extends RuntimeException
{
    public static function named(string $database): self
    {
        return new self(
            "Refusing to run the test suite against `{$database}`: RefreshDatabase starts with migrate:fresh, which drops "
            .'every table there. A test database is named `'.TestDatabase::FAMILY.'`, or `'.TestDatabase::FAMILY.'` with a '
            .'suffix. Check for an exported DB_DATABASE, a cached config (php artisan config:clear) and that phpunit.xml is '
            .'the configuration PHPUnit loaded.'
        );
    }

    public static function notIsolated(string $isolated, string $database): self
    {
        return new self(
            "The test app reads `{$database}`, not `{$isolated}`, the database this process made and wrote to DB_DATABASE: "
            .'a cached config (php artisan config:clear) or a connection that does not read env(\'DB_DATABASE\') would '
            .'share one database between runs.'
        );
    }

    public static function unsupportedDriver(string $driver): self
    {
        return new self(
            'IsolatesTestDatabase gives each process a MariaDB or MySQL database of its own, and leaves an in-memory SQLite '
            ."one as it is: the test connection's `{$driver}` driver is neither."
        );
    }
}
