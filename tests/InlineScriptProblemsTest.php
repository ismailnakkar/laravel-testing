<?php

declare(strict_types=1);

namespace Testing\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Testing\ChecksInlineScripts;

/** What the check names in views that break it, and what it lets through. */
class InlineScriptProblemsTest extends TestCase
{
    private const array FOUND = [
        'handlers.blade.php' => ['on* attribute' => 2],
        'inline.blade.php' => ['inline <script>' => 2],
        'partials/mixed.blade.php' => ['inline <script>' => 1, 'on* attribute' => 1],
        'url.blade.php' => ['javascript: URL' => 2],
    ];

    public function test_every_kind_is_counted_per_view_and_a_blade_comment_is_not(): void
    {
        $this->assertSame(self::FOUND, (new BrokenViews('views'))->inlineScripts());
    }

    public function test_a_piece_beyond_the_kept_ones_fails_the_check_with_what_to_do(): void
    {
        $views = new BrokenViews('views');
        $views->kept = array_slice(self::FOUND, 1);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Move it to a script file, or add it to keptInlineScripts() with its reason.');

        $views->test_no_view_carries_inline_javascript_beyond_the_kept_pieces();
    }

    public function test_a_kept_piece_no_view_holds_any_more_fails_the_check(): void
    {
        $views = new BrokenViews('views');
        $views->kept = [...self::FOUND, 'gone.blade.php' => ['inline <script>' => 1]];

        $this->expectException(AssertionFailedError::class);

        $views->test_no_view_carries_inline_javascript_beyond_the_kept_pieces();
    }

    public function test_a_kept_list_in_any_order_passes(): void
    {
        $views = new BrokenViews('views');
        $views->kept = array_map(array_reverse(...), array_reverse(self::FOUND));

        $views->test_no_view_carries_inline_javascript_beyond_the_kept_pieces();

        $this->addToAssertionCount(1);
    }

    public function test_without_a_booted_app_the_check_says_so(): void
    {
        $checks = new class('unbooted') extends TestCase
        {
            use ChecksInlineScripts {
                inlineScriptViewPaths as public;
            }
        };

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains("extend the app's TestCase");

        $checks->inlineScriptViewPaths();
    }
}
