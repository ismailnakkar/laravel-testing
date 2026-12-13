<?php

declare(strict_types=1);

namespace Testing\Tests;

/** What each check names in an app that fails every one. */
class TranslationProblemsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->useLangPath(BrokenTranslations::APP.'/lang');
    }

    public function test_drifted_lines_are_named(): void
    {
        $this->assertSame([
            'lang/fr/general.php: [gone] is missing',
            'lang/fr/general.php: [extra] is not in en',
            'lang/fr/general.php: [welcome] has other placeholders than en',
            'lang/fr/general.php: [terms] has other markup than en',
            'lang/fr/general.php: [apples] has other plural branches than fr takes',
            'lang/fr/general.php: [nested.deep] is empty',
            'lang/fr/general.php: [empty] is a line where en has a group',
            'lang/es/general.php is missing',
            'lang/fr/old.php is not in en',
            'lang/fr/validation.php: [accepted] has other placeholders than en',
        ], $this->checks()->translationDrift());
    }

    public function test_drifted_package_overrides_are_named(): void
    {
        $this->assertSame([
            'lang/vendor/ghost/fr/mail.php: no package registers the [ghost] namespace',
            'lang/vendor/shop/en/mail.php: [unknown] is not a line of shop::mail',
            'lang/vendor/shop/en/mail.php: [farewell] is empty',
            'lang/vendor/shop/en/mail.php: [farewell] is reworded, but not in fr',
            'lang/vendor/shop/en/mail.php: [unknown] is reworded, but not in fr',
            'lang/vendor/shop/en/mail.php: [greeting] is reworded, but not in es',
            'lang/vendor/shop/en/mail.php: [farewell] is reworded, but not in es',
            'lang/vendor/shop/en/mail.php: [unknown] is reworded, but not in es',
            'lang/vendor/shop/fr/mail.php: [greeting] has other placeholders than en',
        ], $this->checks()->packageOverrideDrift());
    }

    public function test_a_source_only_package_group_needs_no_rewording_in_other_languages(): void
    {
        $checks = new class('source-only') extends BrokenTranslations
        {
            /** @return list<string> */
            protected function sourceOnlyGroups(): array
            {
                return ['shop::mail'];
            }
        };

        $this->assertSame([
            'lang/vendor/ghost/fr/mail.php: no package registers the [ghost] namespace',
            'lang/vendor/shop/en/mail.php: [unknown] is not a line of shop::mail',
            'lang/vendor/shop/en/mail.php: [farewell] is empty',
            'lang/vendor/shop/fr/mail.php: [greeting] has other placeholders than en',
        ], $checks->packageOverrideDrift());
    }

    public function test_unknown_keys_are_named(): void
    {
        $this->assertSame([
            'app/Rules/Available.php: [general.missing]',
            'resources/views/bad.blade.php: [general.missing]',
            'resources/views/bad.blade.php: [General] is the General group file on macOS',
            'resources/views/bad.blade.php: [shop::mail.nope]',
            'resources/views/bad.blade.php: [ghost::mail.boo]',
            'routes/web.php: [general.unrouted]',
            'a constant: [general.absent]',
        ], $this->checks()->unknownKeys());
    }

    public function test_sentences_are_named(): void
    {
        $this->assertSame([
            "app/Rules/Available.php: 'A sentence'",
            "bootstrap/app.php: 'Slow down'",
            "resources/views/bad.blade.php: 'general.'",
            "resources/views/bad.blade.php: 'A plain sentence'",
            "resources/views/bad.blade.php: 'General'",
        ], $this->checks()->sentencesInCode());
    }

    public function test_keys_the_scan_cannot_read_are_named(): void
    {
        $this->assertSame([
            'resources/views/bad.blade.php',
            'resources/views/double-quoted.blade.php',
            'resources/views/interpolated.blade.php',
        ], $this->checks()->unscannableKeys());
    }

    public function test_misplaced_and_missing_no_break_spaces_are_named(): void
    {
        $this->assertSame([
            'lang/en/general.php: [spaced]',
            'lang/fr/general.php: [spaced]',
        ], $this->checks()->spacingProblems());
    }

    private function checks(): BrokenTranslations
    {
        return new BrokenTranslations('checks');
    }
}
