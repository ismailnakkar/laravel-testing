<?php

declare(strict_types=1);

namespace Testing\Tests;

use Testing\ChecksInlineScripts;
use Testing\InlineScript;

/** The check itself, run over an app with two view paths that keeps one frame-buster. */
class ChecksInlineScriptsTest extends TestCase
{
    use ChecksInlineScripts;

    private const string APP = __DIR__.'/Fixtures/inline-scripts/good';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('view.paths', [self::APP.'/views', self::APP.'/package-views']);
    }

    /** @return array<string, array<string, int>> */
    protected function keptInlineScripts(): array
    {
        return [
            'layouts/links.blade.php' => [InlineScript::scriptElement->value => 1], // the frame-buster
        ];
    }

    public function test_the_view_paths_are_the_view_finders(): void
    {
        $this->assertSame([self::APP.'/views', self::APP.'/package-views'], $this->inlineScriptViewPaths());
    }
}
