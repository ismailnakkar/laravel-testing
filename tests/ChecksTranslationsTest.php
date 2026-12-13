<?php

declare(strict_types=1);

namespace Testing\Tests;

use Testing\ChecksTranslations;

/** The checks themselves, run over an app that passes every one; its lang folder is lang_path(), not lang at its root. */
class ChecksTranslationsTest extends TestCase
{
    use ChecksTranslations;

    private const string APP = __DIR__.'/Fixtures/translations/good';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->useLangPath(self::APP.'/resources/lang');
        $app['translator']->addNamespace('shop', self::APP.'/packages/shop/lang');
    }

    protected function translationLocales(): array
    {
        return ['en', 'fr', 'ar'];
    }

    protected function translationBasePath(): string
    {
        return self::APP;
    }

    /** @return list<string> */
    protected function staffOnlyPaths(): array
    {
        return ['app/Admin'];
    }

    /** @return list<string> */
    protected function sourceOnlyGroups(): array
    {
        return ['settings'];
    }

    /** @return list<string> */
    protected function constantKeys(): array
    {
        return ['members/links.title'];
    }

    /** @return list<string> */
    protected function ignoredKeys(): array
    {
        return ['validation.attributes.'];
    }
}
