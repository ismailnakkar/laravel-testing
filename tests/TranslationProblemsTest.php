<?php

declare(strict_types=1);

namespace Testing\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Testing\ChecksTranslations;

/** What each check names in an app that fails every one. */
class TranslationProblemsTest extends TestCase
{
    public function test_drifted_lines_are_named(): void
    {
        $this->assertSame([
            'lang/fr/general.php: [gone] is missing',
            'lang/fr/general.php: [extra] is not in en',
            'lang/fr/general.php: [welcome] has other placeholders than en',
            'lang/fr/general.php: [terms] has other markup than en',
            'lang/fr/general.php: [apples] has other plural branches than fr takes',
            'lang/fr/general.php: [nested.deep] is empty',
            'lang/es/general.php is missing',
        ], $this->checks()->translationDrift());
    }

    public function test_drifted_package_overrides_are_named(): void
    {
        $this->assertSame([
            'lang/vendor/ghost/fr/mail.php: no package registers the [ghost] namespace',
            'lang/vendor/shop/en/mail.php: [unknown] is not a line of shop::mail',
            'lang/vendor/shop/en/mail.php: [unknown] is reworded, but not in fr',
            'lang/vendor/shop/en/mail.php: [greeting] is reworded, but not in es',
            'lang/vendor/shop/en/mail.php: [unknown] is reworded, but not in es',
        ], $this->checks()->packageOverrideDrift());
    }

    public function test_unknown_keys_are_named(): void
    {
        $this->assertSame([
            'resources/views/bad.blade.php: [general.missing]',
            'resources/views/bad.blade.php: [General] is the General group file on macOS',
            'resources/views/bad.blade.php: [shop::mail.nope]',
            'resources/views/bad.blade.php: [ghost::mail.boo]',
            'a constant: [general.absent]',
        ], $this->checks()->unknownKeys());
    }

    public function test_sentences_are_named(): void
    {
        $this->assertSame([
            "resources/views/bad.blade.php: 'general.'",
            "resources/views/bad.blade.php: 'A plain sentence'",
            "resources/views/bad.blade.php: 'General'",
        ], $this->checks()->sentencesInCode());
    }

    public function test_keys_the_scan_cannot_read_are_named(): void
    {
        $this->assertSame(['resources/views/bad.blade.php'], $this->checks()->unscannableKeys());
    }

    public function test_misplaced_and_missing_no_break_spaces_are_named(): void
    {
        $this->assertSame([
            'lang/en/general.php: [spaced]',
            'lang/fr/general.php: [spaced]',
        ], $this->checks()->spacingProblems());
    }

    public function test_overrides_without_a_booted_app_or_their_paths_say_so(): void
    {
        $checks = new class('unbooted') extends TestCase
        {
            use ChecksTranslations {
                packageOverrideDrift as public;
            }

            protected function translationLocales(): array
            {
                return ['en', 'fr'];
            }

            protected function translationBasePath(): string
            {
                return __DIR__.'/Fixtures/translations/good';
            }
        };

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('list them in packageLangPaths()');

        $checks->packageOverrideDrift();
    }

    private function checks(): BrokenTranslations
    {
        return new BrokenTranslations('checks');
    }
}
