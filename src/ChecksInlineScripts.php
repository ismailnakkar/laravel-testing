<?php

declare(strict_types=1);

namespace Testing;

use Illuminate\Container\Container;
use Illuminate\View\FileViewFinder;
use Symfony\Component\Finder\Finder;

/**
 * Page script lives in script files: a view passes values through data-* attributes and loads its module. The check
 * names every inline <script> body, on* handler attribute and javascript: URL in the app's views beyond the ones it
 * keeps on purpose.
 */
trait ChecksInlineScripts
{
    /** A Blade comment may name the construct it explains. */
    private const string BLADE_COMMENT = '/\{\{--.*?--\}\}/s';

    /**
     * The pieces a view keeps on purpose (a frame-buster, a snippet printed as text), each with its reason in a comment:
     * how many of each kind, by the view's path from its view directory.
     *
     * @return array<string, array<string, int>> `['layouts/links.blade.php' => [InlineScript::scriptElement->value => 1]]`
     */
    protected function keptInlineScripts(): array
    {
        return [];
    }

    /** @return list<string> the directories whose files are views: the view finder's, resources/views in a fresh app */
    protected function inlineScriptViewPaths(): array
    {
        if (! Container::getInstance()->bound('view')) {
            $this->fail('No booted app to name its view paths: extend the app\'s TestCase.');
        }

        $finder = Container::getInstance()->make('view')->getFinder();

        return $finder instanceof FileViewFinder ? array_values($finder->getPaths()) : [resource_path('views')];
    }

    public function test_no_view_carries_inline_javascript_beyond_the_kept_pieces(): void
    {
        $this->assertSame(self::sortedInlineScripts($this->keptInlineScripts()), $this->inlineScripts(), 'Move it to a script file, or add it to keptInlineScripts() with its reason.');
    }

    /** @return array<string, array<string, int>> how many of each kind every view holds, by its path from its view directory */
    protected function inlineScripts(): array
    {
        $found = [];

        foreach (Finder::create()->files()->in($this->inlineScriptViewPaths())->sortByName() as $file) {
            $view = str_replace('\\', '/', $file->getRelativePathname());
            $source = (string) preg_replace(self::BLADE_COMMENT, '', $file->getContents());

            foreach (InlineScript::cases() as $kind) {
                $count = preg_match_all($kind->pattern(), $source);

                if ($count > 0) {
                    $found[$view][$kind->value] = ($found[$view][$kind->value] ?? 0) + $count;
                }
            }
        }

        return self::sortedInlineScripts($found);
    }

    /**
     * @param  array<string, array<string, int>>  $views
     * @return array<string, array<string, int>> by view, then by kind, so a kept list in any order compares
     */
    private static function sortedInlineScripts(array $views): array
    {
        ksort($views);

        return array_map(function (array $kinds): array {
            ksort($kinds);

            return $kinds;
        }, $views);
    }
}
