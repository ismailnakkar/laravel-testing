# laravel-testing

Dev tooling shared by Laravel apps and packages, for `require-dev` only:

- `Testing\IsolatesTestDatabase`: a database per test process, and no test run on a database outside the `testing`
  family.
- `Testing\UsesCommittedDatabase`: tests whose forked workers race on real, committed rows.
- `Testing\FakesBreachList`: the breach list `Password::uncompromised()` asks, faked for every test.
- `Testing\ScriptedSmtpStream`: an SMTP server that answers from a script, for Symfony's real SMTP client.
- `Testing\ChecksTranslations`: an app's translation checks as ready-made PHPUnit tests.
- `Testing\ChecksInlineScripts`: no JavaScript written into a view, as a ready-made PHPUnit test.
- `Testing\ChecksDuplicateIds`: an assertion that no id names two elements of a page.
- `pint.json`: one Pint rule set an app extends.
- `phpstan-app.neon`: one PHPStan preset an app includes.
- `.github/workflows/laravel-app.yml`: one reusable CI workflow for an app.

Stable: within a major it grows only by addition. A rule, check or CI step stricter than this README describes is a
major release, as it can fail a suite that passed; a fix that makes one do what this README says is a patch.

## Install

Needs PHP 8.4+, Laravel 13.23+ and PHPUnit 13.3+.

```bash
composer require --dev ismailnakkar/laravel-testing:^2.2
```

`IsolatesTestDatabase` needs a MariaDB or MySQL user that may create and drop the `testing%` databases (Sail's may).
`UsesCommittedDatabase::concurrently()` also needs the `pcntl` and `posix` extensions (CLI only, as in Sail's image)
and a database server: MariaDB or MySQL, since forked workers can't share SQLite's in-memory database.

## IsolatesTestDatabase

```php
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Testing\IsolatesTestDatabase;

abstract class TestCase extends BaseTestCase
{
    use IsolatesTestDatabase;
}
```

Two runs against one server (a terminal and an editor, two worktrees) would each `migrate:fresh` the other's tables
mid-test. With the trait, each test process runs on a database of its own, `<name>_<pid>` beside the configured
`<name>`:

- Before the first test app of the process boots, a probe app reads the test connection and is thrown away. Its
  database must be in the `testing` family (`testing`, `testing2`, `testing_ci`; SQLite's file name, or `:memory:`),
  else `Testing\UnsafeTestDatabase` stops the run before anything is made: an exported `DB_DATABASE` or a cached config
  never lets `migrate:fresh` empty the app's own database.
- It makes `<name>_<pid>` if missing (the connection's charset and collation) through a connection of its own on no
  database, so `<name>` itself need not exist, and writes it to `DB_DATABASE` (`putenv()`, `$_ENV` and `$_SERVER`). Every
  test app the process boots reads it there through `config/database.php`'s `env('DB_DATABASE')`.
- Every test app is checked again: refused outside the family, and refused on any other database than the one made (a
  cached config, a connection that doesn't read `env('DB_DATABASE')`), which would share one database between runs.
- The process that made the database drops it when it ends. A fork never does, though it inherits the shutdown hook
  (`UsesCommittedDatabase`'s workers end with `SIGKILL` anyway). A failed drop is printed to STDERR, never thrown.
- A run killed outright leaves its database behind; the next run on that pid takes it over, and `migrate:fresh`
  rebuilds it. Pids repeat across containers: runs from two containers on one server want a `TEST_TOKEN` each.

Tokens and parallel runs:

- `TEST_TOKEN` set (a paratest worker outside Laravel's runner, a CI shard): the database is `<name>_<TEST_TOKEN>`,
  letters, digits and underscores kept.
- `php artisan test --parallel`: Laravel's own `TestDatabases` gives each worker `<name>_test_<token>`, so the trait
  makes nothing and only guards. Those databases are Laravel's: kept for the next parallel run unless it is given
  `--drop-databases`, rebuilt with `--recreate-databases`.
- `php artisan test --parallel --without-databases`: Laravel makes none, so the trait makes `<name>_<token>` per worker.

MariaDB and MySQL are isolated, an in-memory SQLite database is left as it is (it is the process's own), and any other
driver is refused unless Laravel's `--parallel` isolates it. The trait overrides `createApplication()`, around the
parent's (Laravel's `bootstrap/app.php`, or Testbench's app): the base test case defines none of its own.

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

## ScriptedSmtpStream

Symfony's real SMTP client, talking to a server that greets, takes `HELO`, answers each command with the next scripted
reply, then `221` to `QUIT`: a test sees what the app does with a server's answer (a refused address, say) without a
socket.

```php
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Testing\ScriptedSmtpStream;

config(['mail.default' => 'scripted', 'mail.mailers.scripted' => ['transport' => 'scripted']]);

// MAIL FROM, RCPT TO, then the RSET after the refusal. A second mail would find no reply left.
Mail::extend('scripted', fn (): SmtpTransport => new SmtpTransport(new ScriptedSmtpStream([
    '250 sender ok',
    '550 Invalid recipient address.',
    '250 reset',
])));
```

`SmtpTransport` only: `EsmtpTransport` needs a socket stream.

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

## ChecksInlineScripts

Page script lives in script files: a view passes values through `data-*` attributes and loads its module. The check is
one PHPUnit test on the class that uses the trait, `test_no_view_carries_inline_javascript_beyond_the_kept_pieces`,
which fails on any view that holds more than its kept list says, or less, naming each:

| Kind (`Testing\InlineScript`)       | Counts                                                                    |
|-------------------------------------|---------------------------------------------------------------------------|
| `scriptElement`, `inline <script>`  | a `<script>` with a body: no `src`, no JSON-LD                            |
| `handlerAttribute`, `on* attribute` | an event-handler attribute, quoted or not (`onchange=this.form.submit()`) |
| `javaScriptUrl`, `javascript: URL`  | a `javascript:` URL                                                       |

A Blade comment (`{{-- … --}}`) may name any of them.

```php
use Testing\ChecksInlineScripts;
use Testing\InlineScript;

class InlineScriptTest extends TestCase
{
    use ChecksInlineScripts;

    protected function keptInlineScripts(): array
    {
        return [
            'layouts/links.blade.php' => [InlineScript::scriptElement->value => 1], // the frame-buster
        ];
    }
}
```

| Hook                      | Default                                               | Says                                                                                     |
|---------------------------|-------------------------------------------------------|------------------------------------------------------------------------------------------|
| `keptInlineScripts()`     | `[]`                                                  | the pieces kept on purpose: how many of each kind, by the view's path from its directory |
| `inlineScriptViewPaths()` | the view finder's paths (`resources/views` in an app) | the directories whose files are views                                                    |

The default view paths come from the booted app: the class extends the app's `TestCase`. The finder behind the test,
`inlineScripts()`, is protected, for a test of its own.

## ChecksDuplicateIds

An id names one element: a second one breaks `<label for>`, `aria-labelledby` and `aria-describedby`, `#fragment` links
and `getElementById()`, which all find the first. The trait, on the app's `TestCase` (any PHPUnit test case: it needs
no app), gives every test `assertNoDuplicateIds()`, which fails naming each id the page holds more than once and how
many times, in the order the page first uses them:

```php
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Testing\ChecksDuplicateIds;

abstract class TestCase extends BaseTestCase
{
    use ChecksDuplicateIds;
}
```

```php
$this->assertNoDuplicateIds($this->get(route('settings'))->assertOk());
$this->assertNoDuplicateIds($this->blade('<x-password-card />'));
// Each id names one element; these name more than one: "password" (2 times).
```

It takes a `TestResponse` (a streamed one read through `streamedContent()`), a rendered view or component, or any
`Stringable` or string of markup, and parses it with PHP's HTML5 parser (`Dom\HTMLDocument`), as a browser builds the
page:

- Ids are compared exactly: `password` and `Password` are two ids, as in HTML.
- An empty `id=""` names nothing (`getElementById('')` finds no element) and is skipped.
- A `<template>`'s content is not part of the page until a script clones it, so its ids are not counted. A script that
  stamps one in is the script's test.
- SVG and MathML ids share the page's: an inline `<symbol id="icon">` beside an `<img id="icon">` is named. So does
  `<noscript>` content, which a visitor without script gets.
- Markup that starts with a table part (`<tr>`, `<td>`, `<th>`, `<thead>`, `<tbody>`, `<tfoot>`, `<caption>`, `<col>`,
  `<colgroup>`), such as a component that renders a row, is parsed inside a `<table>`: as a page, the parser drops those
  tags outside a table, ids and all.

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

## PHPStan

`phpstan-app.neon` is what an app's PHPStan shares: Larastan's extension, level 5, `parseModelCastsMethod` (Larastan
reads each model's `casts()` body, which its `: array` return type alone doesn't carry), and one ignore: Mockery's
calls on a facade (`Log::shouldHaveReceived()`, `Queue::pushed()`) in the app's `tests/`, never named unmatched in an
app that has none. An app's `phpstan.neon` includes it in place of Larastan's extension, which may be included only
once, and keeps its own paths, baseline and anything stricter (a higher level wins):

```neon
includes:
    - vendor/ismailnakkar/laravel-testing/phpstan-app.neon
    - phpstan-baseline.neon

parameters:
    paths:
        - app
        - database
        - routes
        - tests
```

PHPStan reads a relative path in an included file from that file's folder, so the preset holds none of the app's: it
finds Larastan beside PHPStan (`%rootDir%`), and scopes the ignore to `tests/` under the directory PHPStan runs from, the
app's root. Needs Larastan 3.9+ in `require-dev` (Composer refuses an older one beside this package).

## CI workflow

`.github/workflows/laravel-app.yml` is a reusable workflow (`on: workflow_call`) with three jobs:

- PHP: `composer install`, `composer audit`, `pint --test`, PHPStan, `npm ci`, the asset build, the tests against a
  MariaDB service (and a Redis one when asked) with `--order-by=random`, and `route:cache`.
- Frontend: `npm audit --audit-level=high`, `npm run typecheck`, `npm run lint` and `npm run test:js`.
- Obfuscator build, opt-in: a build with `OBFUSCATOR_ENABLE=true` must log
  [`@ismailnakkar/vite-obfuscator`](https://github.com/ismailnakkar/vite-obfuscator)'s `Obfuscating` line and leave
  none of the listed identifiers readable in any `.js` file under `public/build/assets`, nested folders included; with
  a boundary entry and module, importing that module outside the island must fail the build at the plugin's guard.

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
    uses: ismailnakkar/laravel-testing/.github/workflows/laravel-app.yml@v2.2.0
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
user may create; exported `DB_*` variables win, as in CI. `IsolatesTestDatabase`'s tests make and drop
`testing_laravel_testing_*` databases, run whole suites in processes of their own, and run PHPStan on a fixture app.

## Upgrading

### From 2.1

- The package needs Laravel 13.23+ and PHPUnit 13.3+: an app on an older Laravel or PHPUnit moves up first.
- `ChecksDuplicateIds` is new and opt-in.
- The CI workflow's obfuscator job now searches every `.js` file under `public/build/assets`, nested folders included:
  an app whose Vite build nests its chunks had them skipped. Move the `uses:` ref to `@v2.2.0`; a nested chunk that
  shows a listed identifier now fails the job.

```bash
composer require --dev ismailnakkar/laravel-testing:^2.2
```

### From 2.0

Nothing changes for a suite that passed: `IsolatesTestDatabase`, `ScriptedSmtpStream`, `ChecksInlineScripts` and
`phpstan-app.neon` are new and opt-in. Composer now refuses Larastan below 3.9 beside this package.

```bash
composer require --dev ismailnakkar/laravel-testing:^2.1
```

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
