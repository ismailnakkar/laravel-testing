<?php

declare(strict_types=1);

namespace Testing\Tests;

use PHPUnit\Framework\TestCase;
use Testing\ChecksTranslations;

/** An app that fails every check, with no booted app: the hooks say it all. Not a test itself (no Test suffix). */
class BrokenTranslations extends TestCase
{
    use ChecksTranslations {
        translationDrift as public;
        packageOverrideDrift as public;
        unknownKeys as public;
        sentencesInCode as public;
        unscannableKeys as public;
        spacingProblems as public;
    }

    private const string APP = __DIR__.'/Fixtures/translations/bad';

    protected function translationLocales(): array
    {
        return ['en', 'fr', 'es'];
    }

    protected function translationBasePath(): string
    {
        return self::APP;
    }

    /** @return array<string, string> */
    protected function packageLangPaths(): array
    {
        return ['shop' => self::APP.'/packages/shop/lang'];
    }

    /** @return list<string> */
    protected function constantKeys(): array
    {
        return ['general.absent'];
    }
}
