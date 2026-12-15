<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;

/**
 * The preset, included by an app whose vendor folder holds this package (linked, as a path repository installs it) and
 * PHPStan with Larastan beside it, analysed from the app's root.
 */
class PhpstanPresetTest extends TestCase
{
    private const string APP = __DIR__.'/Fixtures/phpstan-app';

    private const string PACKAGE = __DIR__.'/..';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/phpstan-app-'.getmypid();
        $files = new Filesystem;
        $files->copyDirectory(self::APP, $this->root);
        // Larastan boots the app's bootstrap/app.php, which writes its package manifest here.
        $files->ensureDirectoryExists("{$this->root}/bootstrap/cache");
        $files->ensureDirectoryExists("{$this->root}/vendor/ismailnakkar");
        $files->link((string) realpath(self::PACKAGE), "{$this->root}/vendor/ismailnakkar/laravel-testing");
        // As Composer's: PHPStan loads it from the working directory, and Larastan makes models from it.
        $files->put("{$this->root}/vendor/autoload.php", sprintf(
            "<?php\n\n\$loader = require %s;\n\$loader->addPsr4('App\\\\', dirname(__DIR__).'/app/');\n\nreturn \$loader;\n",
            var_export(realpath(self::PACKAGE.'/vendor/autoload.php'), true),
        ));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_an_app_gets_larastan_at_level_5_with_casts_read_and_the_tests_mockery_calls_ignored(): void
    {
        $this->assertSame([
            'app/Report.php' => [
                'Method App\Report::verified() should return string but returns bool.',
                'Parameter #2 $times of function str_repeat expects int, array<int, int> given.',
                'Call to an undefined static method Illuminate\Support\Facades\Log::shouldHaveReceived().',
            ],
        ], $this->analyse());
    }

    public function test_an_app_whose_tests_spy_on_no_facade_hears_nothing_of_the_ignore(): void
    {
        file_put_contents("{$this->root}/tests/FacadeSpy.php", "<?php\n\nnamespace Tests;\n\nclass FacadeSpy {}\n");
        file_put_contents("{$this->root}/app/Report.php", "<?php\n\nnamespace App;\n\nclass Report {}\n");

        $this->assertSame([], $this->analyse());
    }

    /** @return array<string, list<string>> each file's messages, by its path from the app's root */
    private function analyse(): array
    {
        // This package's PHPStan, with its Larastan beside it in vendor.
        $run = Process::path($this->root)->run([
            PHP_BINARY, (string) realpath(self::PACKAGE.'/vendor/bin/phpstan'), 'analyse',
            '--error-format=json', '--no-progress', '--memory-limit=1G',
        ]);
        $report = json_decode($run->output(), true);

        $this->assertIsArray($report, $run->errorOutput());
        $this->assertSame([], $report['errors'], 'PHPStan could not run the app\'s config.');

        $messages = [];

        foreach ($report['files'] as $file => $found) {
            $messages[substr($file, strlen((string) realpath($this->root)) + 1)] = array_column($found['messages'], 'message');
        }

        return $messages;
    }
}
