# laravel-testing

Dev tooling shared by Laravel apps and packages, for `require-dev` only:

- `Testing\UsesCommittedDatabase`: tests whose forked workers race on real, committed rows.
- `Testing\FakesBreachList`: the breach list `Password::uncompromised()` asks, faked for every test.
- `Testing\ChecksTranslations`: an app's translation checks as ready-made PHPUnit tests.
- `pint.json`: one Pint rule set an app extends.
- `.github/workflows/laravel-app.yml`: one reusable CI workflow for an app.

Stable: within a major it grows only by addition. A rule, check or CI step stricter than this README describes is a
major release, as it can fail a suite that passed; a fix that makes one do what this README says is a patch.

## Install

Needs PHP 8.4+, Laravel 13 and PHPUnit 12.5.8+.

```bash
composer require --dev ismailnakkar/laravel-testing:^2.0
```

`UsesCommittedDatabase::concurrently()` also needs the `pcntl` and `posix` extensions (CLI only, as in Sail's image)
and a database server: MariaDB or MySQL, since forked workers can't share SQLite's in-memory database.

## UsesCommittedDatabase

A class using it runs without RefreshDatabase's per-test transaction: each test migrates afresh (through
`migrateDatabases()`, so the suite's seeders and overrides run) and its rows are committed, which forked workers need
to see one another's writes. It brings `RefreshDatabase` itself: a base class may use that too, but the test class must
not name both.

```php
use Testing\UsesCommittedDatabase;

class BalanceRaceTest extends TestCase
{
    use UsesCommittedDatabase;

    public function test_two_debits_never_overdraw(): void
    {
        $user = User::factory()->create(['balance' => 5]);
        $debit = fn () => app(Wallet::class)->debit($user, 5);

        $results = $this->concurrently([$debit, $debit]);

        $this->assertEqualsCanonicalizing([true, false], $results);
    }
}
```

`concurrently(array $workers, ?string $pauseAfter = 'for update', bool $snapshotIsolation = false): array` forks one
process per worker and releases them together. Each pauses 150 ms after its first query containing `$pauseAfter`, a
locking read by default, so the others reach the same lock while it is held; `null` lets the workers time themselves.
On MariaDB 11.6+, `innodb_snapshot_isolation` is off in the workers unless `$snapshotIsolation` is true: it turns a lost
race into error 1020, which `DB::transaction()` retries, masking a lock gap. It returns each worker's result, which must
be JSON-encodable, in order. A worker that throws, returns something JSON can't carry, or stays silent for 15 s fails
the test with its error; a silent one is killed, so it never holds a lock over the next test.

A worker ends with `SIGKILL`, never `exit()`: the suite's shutdown functions and destructors (one that drops a
per-process test database, say) never run in a fork, and a fork never goes on running tests.

Before the class, a `#[BeforeClass]` hook marks RefreshDatabase's state unmigrated, as Testbench registers a package's
migration paths only while nothing is migrated; nothing marks it migrated again, so the next transactional class
migrates afresh over the committed rows. A Testbench class needs no `#[ResetRefreshDatabaseState]` for it.

## FakesBreachList

```php
use Testing\FakesBreachList;

abstract class TestCase extends BaseTestCase
{
    use FakesBreachList;
}
```

Laravel calls its `setUpFakesBreachList()` before each test (Testbench too), which fakes Have I Been Pwned's range API:
no request leaves the suite, and the list holds only the passwords a test leaks.

```php
$this->leakPassword('correct horse battery staple'); // Password::uncompromised() now refuses it
$this->takeBreachListDown();                          // the API's requests throw a ConnectionException
```

## ChecksTranslations

The checks as PHPUnit tests on the class that uses the trait, each naming every problem it finds:

| Test                                                                         | Fails on                                                                                                                                                                                                          |
|------------------------------------------------------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `test_every_language_has_every_source_line_with_the_same_placeholders_markup_and_plurals` | a group file or line another language lacks; a line the source lacks (the framework's own lines excepted); an empty line; other `:placeholders` or HTML tags; other plural branches than the language takes |
| `test_every_package_override_rewords_lines_the_package_has`                  | a `lang/vendor` namespace no package registers; a key the package doesn't have; a translated override that drifts from the source the app reads; a source rewording another language doesn't reword |
| `test_every_key_the_code_names_exists_in_the_source_language`                | a `group.key` or `package::group.key` literal (or a `constantKeys()` key) with no line; a plain word naming a group file, which is that whole group on a case-insensitive disk                                  |
| `test_member_facing_code_names_keys_not_sentences`                           | a sentence passed to `__()`, `trans_choice()`, `@lang()` or `$fail('…')->translate()` outside `staffOnlyPaths()`                                                                                                   |
| `test_member_facing_keys_are_single_quoted_literals`                         | a double-quoted or concatenated key, which the scan can't read                                                                                                                                                    |
| `test_french_keeps_its_no_break_spaces_and_no_other_language_holds_one`      | a plain space before `; ! ? »`, before a `:` that starts no placeholder or after `«` in French; a no-break space in any other language (overrides included)                                                       |

Plural branches: a plain plural line has one branch per plural form of the language, as Laravel's `MessageSelector`
counts them (Arabic six, French two); a line whose every branch names its counts (`{0}`, `[3,10]`) may have any number;
a translation of a source line that names its counts may follow it branch for branch. A pipe with a space on each side
(`Title | :site`) is text, not a branch.

```php
use Testing\ChecksTranslations;

class TranslationsTest extends TestCase
{
    use ChecksTranslations;

    protected function translationLocales(): array
    {
        return Locale::codes();
    }

    protected function staffOnlyPaths(): array
    {
        return ['app/Http/Controllers/Admin', 'resources/views/admin'];
    }

    protected function sourceOnlyGroups(): array
    {
        return ['settings', 'vhit::reports'];
    }
}
```

English (`en`) is the source language every other one is checked against, as the framework's own lines are. The lang
folder is the app's `lang_path()`, and the code scanned for keys is a fresh Laravel app's: `app`, `bootstrap/app.php`,
`resources/views` and `routes`.

The hooks, all but the first with a default:

| Hook                    | Default                                | Says                                                                                         |
|-------------------------|----------------------------------------|----------------------------------------------------------------------------------------------|
| `translationLocales()`  | (required)                             | every language, `en` included                                                                |
| `translationBasePath()` | the Composer root package's directory  | the project's root                                                                           |
| `staffOnlyPaths()`      | `[]`                                   | path prefixes only staff read, which may hold plain sentences                               |
| `sourceOnlyGroups()`    | `[]`                                   | groups only the source language has: `group`, or `namespace::group` for a reworded package's |
| `constantKeys()`        | `[]`                                   | keys passed through a constant, which the literal scan can't see                            |
| `ignoredKeys()`         | `[]`                                   | `group.key` prefixes another test owns (`validation.attributes.`)                            |
| `packageLangPaths()`    | the app's translator namespaces        | each namespace and its package's lang directory                                              |

The checks read files, but take the lang folder from the booted app: the class extends the app's `TestCase`; without a
booted app, the test says so. The problem finders behind the tests (`translationDrift()`, `packageOverrideDrift()`,
`unknownKeys()`, `sentencesInCode()`, `unscannableKeys()`, `spacingProblems()`) are protected, for a test of its own.

## Pint

`pint.json` is Pint's `laravel` preset, which a fresh Laravel app runs, plus one rule: global classes are imported
(`use Throwable;`), never written inline (`\Throwable`), as the preset already does for namespaced ones. An app's own
`pint.json` extends it:

```json
{
    "extend": "vendor/ismailnakkar/laravel-testing/pint.json",
    "exclude": ["lang"]
}
```

Pint merges the two with `array_replace_recursive()`, one level only: the app keeps its own finder options (`exclude`,
`notName`, `notPath`), which this file never sets, as a list from both would be merged by index. A rule the app sets
replaces this file's.

## CI workflow

`.github/workflows/laravel-app.yml` is a reusable workflow (`on: workflow_call`) with three jobs:

- PHP: `composer install`, `composer audit`, `pint --test`, PHPStan, `npm ci`, the asset build, the tests against a
  MariaDB service (and a Redis one when asked) with `--order-by=random`, and `route:cache`.
- Frontend: `npm audit --audit-level=high`, `npm run typecheck`, `npm run lint` and `npm run test:js`.
- Obfuscator build, opt-in: a build with `OBFUSCATOR_ENABLE=true` must log
  [`@ismailnakkar/vite-obfuscator`](https://github.com/ismailnakkar/vite-obfuscator)'s `Obfuscating` line and leave
  none of the listed identifiers readable; with a boundary entry and module, importing that module outside the island
  must fail the build at the plugin's guard.

Every job checks the app out without `.env.prod` and keeps the token out of the workspace (`persist-credentials: false`,
setup-php's `github-token: ''`); every action is pinned to a full commit SHA. The app needs the npm scripts `typecheck`,
`lint` and `test:js`, Larastan (or PHPStan) in `require-dev` with the app's `phpstan.neon`, as the PHP job runs
`vendor/bin/phpstan analyse`, and a `.env`-free test run (the job writes `APP_KEY` itself).

```yaml
name: CI

on:
  push:
    branches: [main]
  pull_request:

permissions:
  contents: read

concurrency:
  group: ci-${{ github.ref }}
  cancel-in-progress: true

jobs:
  ci:
    uses: ismailnakkar/laravel-testing/.github/workflows/laravel-app.yml@v2.0.0
    with:
      mariadb-version: '12.3'
      redis: true
      app-env: |
        APP_URL=http://example.test
        APP_SHORT_URL=http://l.example.test
      build: |
        npx vite build
        npx vite build --config vite.fps.config.ts
      obfuscator-names: detectAdblock allowsAdblock
      obfuscator-boundary-entry: resources/js/site.ts
      obfuscator-boundary-module: '@ismailnakkar/visit-ladder'
```

| Input                        | Default                                                | Says                                                         |
|------------------------------|--------------------------------------------------------|--------------------------------------------------------------|
| `php-version`                | `8.5`                                                  | the PHP every job runs                                       |
| `php-extensions`             | `bcmath, curl, intl, mbstring, pdo_mysql, redis, zip`  | setup-php's extensions                                       |
| `node-version`               | `lts/*`                                                | setup-node's version, in step with the app's Sail runtime    |
| `mariadb-version`            | `11.8`                                                 | the MariaDB image tag the tests run against                  |
| `redis`                      | `false`                                                | start Redis for tests that drive it directly                 |
| `app-env`                    | (none)                                                 | `KEY=VALUE` lines every job exports before Composer runs     |
| `build`                      | `npx vite build`                                       | the asset build, one command per line                        |
| `obfuscator-names`           | (none)                                                 | identifiers no built chunk may show; turns the job on        |
| `obfuscator-boundary-entry`  | (none)                                                 | an entry outside the obfuscated island                       |
| `obfuscator-boundary-module` | (none)                                                 | a module only the island may import                          |

Pin the ref to a release tag (tags never move) or to its commit SHA.

## Testing this package

`composer check` runs Pint, PHPStan and PHPUnit, the suite twice (`composer test:neighbours`): in file order and
reversed, so a committed class runs both after and before a transactional neighbour. The suite needs a MariaDB 11.6+
server: `phpunit.xml` points at Sail's (`mariadb`, user `sail`) and the `testing_laravel_testing` schema, which Sail's
user may create; exported `DB_*` variables win, as in CI.

## Upgrading

### From 1.0

- `ChecksTranslations` drops three hooks: `sourceLocale()` (the source is `en`), `langPath()` (the lang folder is the
  app's `lang_path()`) and `translatedCodePaths()` (the scan reads `app`, `bootstrap/app.php`, `resources/views` and
  `routes`). A class that overrode one deletes the override. The class extends the app's `TestCase`, as the lang folder
  comes from the booted app.
- `ChecksTranslations` now checks what it skipped, so a suite that passed may name new problems: keys and sentences in
  `bootstrap/app.php` and `routes`, a group file only another language has, the framework's lines a language
  translates, a double-quoted or concatenated `@lang()` key, and the keys in `$fail('…')->translate()` (a sentence
  there is named by `test_member_facing_code_names_keys_not_sentences`). Fix the lines it names.
- The CI workflow stops a hung job after 30 minutes (PHP) or 15 (the others): move the `uses:` ref to `@v2.0.0`.

```bash
composer require --dev ismailnakkar/laravel-testing:^2.0
```

## Licence

MIT.
