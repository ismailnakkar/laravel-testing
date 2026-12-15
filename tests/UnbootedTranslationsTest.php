<?php

declare(strict_types=1);

namespace Testing\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Testing\ChecksTranslations;

class UnbootedTranslationsTest extends TestCase
{
    public function test_checks_without_a_booted_app_say_so(): void
    {
        $checks = new class('unbooted') extends TestCase
        {
            use ChecksTranslations {
                translationDrift as public;
            }

            protected function translationLocales(): array
            {
                return ['en', 'fr'];
            }
        };

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains("extend the app's TestCase");

        $checks->translationDrift();
    }
}
