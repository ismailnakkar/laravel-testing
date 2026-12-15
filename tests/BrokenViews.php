<?php

declare(strict_types=1);

namespace Testing\Tests;

use PHPUnit\Framework\TestCase;
use Testing\ChecksInlineScripts;

/** Views holding every kind of inline script, checked without an app. Not a test itself (no Test suffix). */
class BrokenViews extends TestCase
{
    use ChecksInlineScripts {
        inlineScripts as public;
    }

    public const string VIEWS = __DIR__.'/Fixtures/inline-scripts/bad/views';

    /** @var array<string, array<string, int>> */
    public array $kept = [];

    /** @return array<string, array<string, int>> */
    protected function keptInlineScripts(): array
    {
        return $this->kept;
    }

    /** @return list<string> */
    protected function inlineScriptViewPaths(): array
    {
        return [self::VIEWS];
    }
}
