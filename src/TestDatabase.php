<?php

declare(strict_types=1);

namespace Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Foundation\Application;
use Throwable;

/**
 * The database IsolatesTestDatabase gives one test process: `<name>_<pid>` (`<name>_<TEST_TOKEN>` under a token),
 * made before the first test app boots and dropped when the process that made it ends.
 *
 * @internal
 */
final class TestDatabase
{
    /** Every test database's name starts with it: `testing`, `testing2`, `testing_ci`. Sail grants its user `testing%`. */
    public const string FAMILY = 'testing';

    /** The drivers this makes a database for. */
    private const array DRIVERS = ['mariadb', 'mysql'];

    private const string IN_MEMORY = ':memory:';

    /** The name the connection made here goes by, apart from the app's own. */
    private const string CONNECTION = 'isolated-test-database';

    /**
     * Whether this process has chosen its database. Static: once per process, whichever test case boots first, and
     * never again, as DB_DATABASE then names the database made here.
     */
    private static bool $prepared = false;

    /** The database made for this process, null when it needs none. */
    private static ?string $isolated = null;

    /**
     * @param  array<string, mixed>  $connection  the test connection's config, on the database the name extends
     * @param  int  $owner  the process that made it and alone drops it
     */
    public function __construct(private readonly array $connection, public readonly string $name, private readonly int $owner) {}

    /**
     * Chooses this process's database before the first test app boots, as config/database.php reads DB_DATABASE while
     * an app boots. $boot builds a probe app, which names the test connection and is thrown away.
     *
     * @param  Closure(): Application  $boot
     */
    public static function prepare(Closure $boot): void
    {
        if (self::$prepared) {
            return;
        }

        if (self::laravelIsolatesEachWorker()) {
            self::$prepared = true;

            return;
        }

        $probe = $boot();
        $connection = self::testConnection($probe);
        $probe['db']->purge();
        $probe->flush();

        self::refuseUnsafe($connection);

        if (! self::isInMemory($connection)) {
            if (! in_array($connection['driver'] ?? null, self::DRIVERS, true)) {
                throw UnsafeTestDatabase::unsupportedDriver((string) ($connection['driver'] ?? ''));
            }

            $database = new self($connection, $connection['database'].'_'.self::token(), (int) getmypid());
            $database->create();
            register_shutdown_function($database->dropFromOwner(...));
            self::useDatabase($database->name);
            self::$isolated = $database->name;
        }

        self::$prepared = true;
    }

    /** Refuses a test app on a database outside the family, or on another than the one this process made. */
    public static function check(Application $app): void
    {
        $connection = self::testConnection($app);

        self::refuseUnsafe($connection);

        if (self::$isolated !== null && $connection['database'] !== self::$isolated) {
            throw UnsafeTestDatabase::notIsolated(self::$isolated, (string) $connection['database']);
        }
    }

    /**
     * RefreshDatabase's migrate:fresh drops every table, so a database outside the family is refused: the name is the
     * guard. SQLite's is its file's name, or in memory.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function refuseUnsafe(array $connection): void
    {
        $database = (string) ($connection['database'] ?? '');
        $name = ($connection['driver'] ?? null) === 'sqlite' ? basename($database) : $database;

        if (! self::isInMemory($connection) && ! str_starts_with($name, self::FAMILY)) {
            throw UnsafeTestDatabase::named($database);
        }
    }

    /** Made if missing: a hard-killed run leaves its database behind, which the next run on that pid migrates afresh. */
    public function create(): void
    {
        $this->outsideTheApp(function (Connection $server): void {
            $grammar = $server->getQueryGrammar();
            $statement = 'create database if not exists '.$grammar->wrap($this->name);

            if (filled($this->connection['charset'] ?? null)) {
                $statement .= ' default character set '.$grammar->wrap((string) $this->connection['charset']);
            }

            if (filled($this->connection['collation'] ?? null)) {
                $statement .= ' default collate '.$grammar->wrap((string) $this->connection['collation']);
            }

            $server->statement($statement);
        });
    }

    /**
     * Dropped by the process that made it alone: a fork (UsesCommittedDatabase's workers) inherits the shutdown hook
     * while the database is still in use. Run at shutdown, so a failure is said, not thrown: it costs disk, never a
     * result.
     */
    public function dropFromOwner(): void
    {
        if (getmypid() !== $this->owner) {
            return;
        }

        try {
            $this->outsideTheApp(fn (Connection $server) => $server->getSchemaBuilder()->dropDatabaseIfExists($this->name));
        } catch (Throwable $e) {
            fwrite(STDERR, "The test database `{$this->name}` was not dropped: {$e->getMessage()}\n");
        }
    }

    /**
     * Through a connection of its own, on no database: the app's may be gone (at shutdown) or inherited by a fork, and
     * the database the name extends need not exist.
     *
     * @param  Closure(Connection): mixed  $statements
     */
    private function outsideTheApp(Closure $statements): void
    {
        $server = new ConnectionFactory(new Container)->make([...$this->connection, 'database' => ''], self::CONNECTION);

        try {
            $statements($server);
        } finally {
            $server->disconnect();
        }
    }

    /**
     * `php artisan test --parallel` gives each worker a `<name>_test_<token>` database of its own (Laravel's
     * TestDatabases) unless told --without-databases.
     */
    private static function laravelIsolatesEachWorker(): bool
    {
        return ! empty($_SERVER['LARAVEL_PARALLEL_TESTING'])
            && ! empty($_SERVER['TEST_TOKEN'])
            && empty($_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
    }

    /** The process's token: TEST_TOKEN (a paratest worker's, a CI shard's) or the pid, kept to an identifier. */
    private static function token(): string
    {
        $token = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($_SERVER['TEST_TOKEN'] ?? ''));

        return filled($token) ? $token : (string) getmypid();
    }

    /** @return array<string, mixed> */
    private static function testConnection(Application $app): array
    {
        $config = $app['config'];

        return (array) $config->get('database.connections.'.$config->get('database.default'));
    }

    /** @param  array<string, mixed>  $connection */
    private static function isInMemory(array $connection): bool
    {
        return ($connection['driver'] ?? null) === 'sqlite' && ($connection['database'] ?? null) === self::IN_MEMORY;
    }

    /** Where config/database.php's env('DB_DATABASE') reads it on every later boot; .env never overrides a set value. */
    private static function useDatabase(string $name): void
    {
        putenv("DB_DATABASE={$name}");
        $_ENV['DB_DATABASE'] = $name;
        $_SERVER['DB_DATABASE'] = $name;
    }
}
