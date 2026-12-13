<?php

declare(strict_types=1);

namespace Testing;

use Composer\InstalledVersions;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use Illuminate\Translation\MessageSelector;
use Illuminate\Translation\Translator;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

trait ChecksTranslations
{
    /** `group.key` or `folder/group.nested.key`, as in lang/en/folder/group.php. */
    private const string TRANSLATION_KEY = '~^([a-z0-9_/-]+)\.([a-z0-9_.-]+)$~';

    /** `package::group.key`: a package's own line. */
    private const string PACKAGE_TRANSLATION_KEY = '~^([a-z0-9-]+)::([a-z0-9_/-]+)\.([a-z0-9_.-]+)$~';

    /** The string literal passed first to __(), trans_choice() or @lang(), single- or double-quoted. */
    private const string TRANSLATION_CALL = '~(?:__|trans_choice|@lang)\(\s*(?:\'((?:\\\\.|[^\'\\\\])*)\'|"((?:\\\\.|[^"\\\\$])*)")~';

    /** The string literal of a validation `$fail('…')->translate()`, which the translator reads later. */
    private const string TRANSLATED_FAIL = '~\$fail\(\s*\'((?:\\\\.|[^\'\\\\])*)\'\s*\)\s*->translate\(~';

    /** A key the literal scan cannot read: double-quoted or concatenated. */
    private const string UNSCANNABLE_KEY = '/(?:__|trans_choice|@lang)\(\s*(?:"|\'[^\']*\'\s*\.)/';

    /** A plain space where French typography wants a no-break one: before ; ! ? » and a colon that starts no placeholder, after «. */
    private const string FRENCH_PLAIN_SPACE = '/ [;!?»]| :(?![a-zA-Z_])|« /u';

    private const string NO_BREAK_SPACE = "\u{00A0}";

    /** Enough counts to meet every plural form MessageSelector knows. */
    private const int PLURAL_PROBE_LIMIT = 200;

    /** The language every other one is checked against, as the framework's own lines are. */
    private const string SOURCE_LOCALE = 'en';

    /** Where a fresh Laravel app keeps the code that names keys, from the project's root. */
    private const array CODE_PATHS = ['app', 'bootstrap/app.php', 'resources/views', 'routes'];

    /** @var array<string, array<string, mixed>> */
    private array $translationFiles = [];

    /** @return list<string> every language the app ships, en included */
    abstract protected function translationLocales(): array;

    /** The project's root: the Composer root package's directory. */
    protected function translationBasePath(): string
    {
        return (string) realpath(InstalledVersions::getRootPackage()['install_path']);
    }

    /** @return list<string> paths, from the project's root, nobody but staff reads: they may hold plain sentences */
    protected function staffOnlyPaths(): array
    {
        return [];
    }

    /** @return list<string> groups only the source language has (an English-only admin's): `group`, or `namespace::group` for a package's the app rewords */
    protected function sourceOnlyGroups(): array
    {
        return [];
    }

    /** @return list<string> keys passed to __() through a constant, which the literal scan cannot see */
    protected function constantKeys(): array
    {
        return [];
    }

    /** @return list<string> `group.key` prefixes another test owns, left out of the comparison with the source */
    protected function ignoredKeys(): array
    {
        return [];
    }

    /** @return array<string, string> each translation namespace an override in lang/vendor names, and its package's lang directory */
    protected function packageLangPaths(): array
    {
        return Container::getInstance()->make('translator')->getLoader()->namespaces();
    }

    public function test_every_language_has_every_source_line_with_the_same_placeholders_markup_and_plurals(): void
    {
        $this->assertNoTranslationProblems($this->translationDrift());
    }

    public function test_every_package_override_rewords_lines_the_package_has(): void
    {
        $this->assertNoTranslationProblems($this->packageOverrideDrift());
    }

    public function test_every_key_the_code_names_exists_in_the_source_language(): void
    {
        $this->assertNoTranslationProblems($this->unknownKeys());
    }

    public function test_member_facing_code_names_keys_not_sentences(): void
    {
        $this->assertNoTranslationProblems($this->sentencesInCode());
    }

    public function test_member_facing_keys_are_single_quoted_literals(): void
    {
        $this->assertNoTranslationProblems($this->unscannableKeys());
    }

    public function test_french_keeps_its_no_break_spaces_and_no_other_language_holds_one(): void
    {
        $this->assertNoTranslationProblems($this->spacingProblems());
    }

    /** @return list<string> */
    protected function translationDrift(): array
    {
        $source = self::SOURCE_LOCALE;
        $problems = [];

        foreach ($this->translationGroups() as $group) {
            if (in_array($group, $this->sourceOnlyGroups(), true)) {
                continue;
            }

            $sourceFile = $this->langDirectory()."/{$source}/{$group}.php";
            $frameworkFile = $this->frameworkLangPath()."/{$source}/{$group}.php";
            $appSourceLines = is_file($sourceFile) ? $this->withoutIgnoredKeys($group, $this->lines($sourceFile)) : [];
            // The source file may override only a few of the framework's lines; the rest are the framework's.
            $sourceLines = array_replace(is_file($frameworkFile) ? $this->withoutIgnoredKeys($group, $this->lines($frameworkFile)) : [], $appSourceLines);

            foreach ($this->otherLocales() as $locale) {
                $file = $this->langDirectory()."/{$locale}/{$group}.php";

                if (! is_file($file)) {
                    if (is_file($sourceFile)) {
                        $problems[] = "{$this->relative($file)} is missing";
                    }

                    continue;
                }

                if (! is_file($sourceFile) && ! is_file($frameworkFile)) {
                    $problems[] = "{$this->relative($file)} is not in {$source}";

                    continue;
                }

                $lines = $this->withoutIgnoredKeys($group, $this->lines($file));

                foreach (array_keys(array_diff_key($appSourceLines, $lines)) as $key) {
                    $problems[] = "{$this->relative($file)}: [{$key}] is missing";
                }

                foreach (array_keys(array_diff_key($lines, $sourceLines)) as $key) {
                    $problems[] = "{$this->relative($file)}: [{$key}] is not in {$source}";
                }

                $problems = [...$problems, ...$this->lineDrift($sourceLines, $lines, $locale, $this->relative($file))];
            }
        }

        return $problems;
    }

    /** @return list<string> */
    protected function packageOverrideDrift(): array
    {
        $problems = [];
        $overrides = $this->overrideFiles();
        $packages = $this->packageLangPaths();

        foreach ($overrides as [$namespace, $locale, $group, $file]) {
            if (! isset($packages[$namespace])) {
                $problems[] = "{$this->relative($file)}: no package registers the [{$namespace}] namespace";

                continue;
            }

            $packageOwn = $this->packageLines($namespace, $group, withOverride: false);
            $lines = $this->lines($file);

            foreach (array_keys(array_diff_key($lines, $packageOwn)) as $key) {
                $problems[] = "{$this->relative($file)}: [{$key}] is not a line of {$namespace}::{$group}";
            }

            if ($locale !== self::SOURCE_LOCALE) {
                // A translation follows the source the app reads: the package's, with the app's rewording over it.
                $problems = [...$problems, ...$this->lineDrift($this->packageLines($namespace, $group, withOverride: true), $lines, $locale, $this->relative($file))];

                continue;
            }

            // The source rewording may name any placeholder the package passes, or make a line it chooses plural.
            foreach ($lines as $key => $line) {
                if (! is_string($line) || trim($line) === '') {
                    $problems[] = "{$this->relative($file)}: [{$key}] is empty";
                }
            }

            if (in_array("{$namespace}::{$group}", $this->sourceOnlyGroups(), true)) {
                continue;
            }

            foreach ($this->otherLocales() as $other) {
                $translated = $this->langDirectory()."/vendor/{$namespace}/{$other}/{$group}.php";
                $theirs = is_file($translated) ? $this->lines($translated) : [];

                foreach (array_keys(array_diff_key($lines, $theirs)) as $key) {
                    $problems[] = "{$this->relative($file)}: [{$key}] is reworded, but not in {$other}";
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    protected function unknownKeys(): array
    {
        $missing = [];

        // A plain word naming a group file is that whole group, as an array, on a case-insensitive disk (macOS).
        $groups = array_unique(array_map(fn (string $file): string => strtolower(basename($file, '.php')), [
            ...(glob($this->langDirectory().'/*/*.php') ?: []),
            ...(glob($this->frameworkLangPath().'/en/*.php') ?: []),
        ]));

        foreach ($this->codeFiles() as $file) {
            foreach ($this->literals((string) file_get_contents($file)) as $literal) {
                if (in_array(strtolower($literal), $groups, true)) {
                    $missing[] = "{$this->relative($file)}: [{$literal}] is the {$literal} group file on macOS";
                }

                if (! $this->keyExists($literal)) {
                    $missing[] = "{$this->relative($file)}: [{$literal}]";
                }
            }
        }

        foreach ($this->constantKeys() as $key) {
            if ((preg_match(self::TRANSLATION_KEY, $key) !== 1 && preg_match(self::PACKAGE_TRANSLATION_KEY, $key) !== 1)
                || ! $this->keyExists($key)) {
                $missing[] = "a constant: [{$key}]";
            }
        }

        return array_values(array_unique($missing));
    }

    /** @return list<string> */
    protected function sentencesInCode(): array
    {
        $sentences = [];

        foreach ($this->memberFacingFiles() as $file) {
            foreach ($this->literals((string) file_get_contents($file)) as $literal) {
                if (preg_match(self::TRANSLATION_KEY, $literal) !== 1 && preg_match(self::PACKAGE_TRANSLATION_KEY, $literal) !== 1) {
                    $sentences[] = "{$this->relative($file)}: '{$literal}'";
                }
            }
        }

        return $sentences;
    }

    /** @return list<string> */
    protected function unscannableKeys(): array
    {
        return array_values(array_map(
            fn (string $file): string => $this->relative($file),
            array_filter($this->memberFacingFiles(), fn (string $file): bool => preg_match(self::UNSCANNABLE_KEY, (string) file_get_contents($file)) === 1),
        ));
    }

    /** @return list<string> */
    protected function spacingProblems(): array
    {
        $found = [];

        foreach ($this->translationLocales() as $locale) {
            $files = [
                ...$this->phpFiles($this->langDirectory().'/'.$locale),
                ...array_column(array_filter($this->overrideFiles(), fn (array $override): bool => $override[1] === $locale), 3),
            ];

            foreach ($files as $file) {
                foreach ($this->lines($file) as $key => $line) {
                    if (is_string($line) && ($this->isFrench($locale) ? preg_match(self::FRENCH_PLAIN_SPACE, $line) === 1 : str_contains($line, self::NO_BREAK_SPACE))) {
                        $found[] = "{$this->relative($file)}: [{$key}]";
                    }
                }
            }
        }

        return $found;
    }

    /** @param  list<string>  $problems */
    private function assertNoTranslationProblems(array $problems): void
    {
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @param  array<string, mixed>  $sourceLines
     * @param  array<string, mixed>  $lines
     * @return list<string>
     */
    private function lineDrift(array $sourceLines, array $lines, string $locale, string $where): array
    {
        $problems = [];

        foreach (array_intersect_key($lines, $sourceLines) as $key => $line) {
            $source = $sourceLines[$key];

            // Arr::dot() keeps an empty group as a key, as the framework's validation.attributes: no line to compare.
            if ($line === [] && $source === []) {
                continue;
            }

            if (! is_string($line) || trim($line) === '') {
                $problems[] = "{$where}: [{$key}] is empty";
            } elseif (! is_string($source)) {
                $problems[] = "{$where}: [{$key}] is a line where ".self::SOURCE_LOCALE.' has a group';
            } elseif ($this->placeholders($line) !== $this->placeholders($source)) {
                $problems[] = "{$where}: [{$key}] has other placeholders than ".self::SOURCE_LOCALE;
            } elseif ($this->tags($line) !== $this->tags($source)) {
                $problems[] = "{$where}: [{$key}] has other markup than ".self::SOURCE_LOCALE;
            } elseif (! $this->hasPluralBranches($line, $source, $locale)) {
                $problems[] = "{$where}: [{$key}] has other plural branches than {$locale} takes";
            }
        }

        return $problems;
    }

    /**
     * Whether a line has as many plural branches as the language needs: one per plural form it has (Arabic six, French
     * two), or any number when each names its counts ({0}, [3,10]). A source line that names its counts may also be
     * followed branch for branch.
     */
    private function hasPluralBranches(string $line, string $source, string $locale): bool
    {
        $sourceBranches = explode('|', $source);
        $branches = substr_count($line, '|') + 1;
        // A pipe with a space on each side is a separator in the text ("Title | :site"); only a tight one or a branch
        // that names its counts makes a plural line.
        $counted = fn (array $segments): array => preg_grep('/^\s*[\{\[\]]/', $segments) ?: [];

        if (preg_match('/(?<! )\||\|(?! )/', $source) !== 1 && $counted($sourceBranches) === []) {
            return $branches === count($sourceBranches);
        }

        $selector = new MessageSelector;
        $forms = count(array_unique(array_map(
            fn (int $count): int => $selector->getPluralIndex($locale, $count),
            range(0, self::PLURAL_PROBE_LIMIT),
        )));

        // A line whose every branch names its counts covers them all, whatever the source does.
        return $branches === $forms
            || count($counted(explode('|', $line))) === $branches
            || ($branches === count($sourceBranches) && $counted($sourceBranches) !== []);
    }

    private function keyExists(string $literal): bool
    {
        if (preg_match(self::PACKAGE_TRANSLATION_KEY, $literal, $key) === 1) {
            return isset($this->packageLangPaths()[$key[1]])
                && array_any(array_keys($this->packageLines($key[1], $key[2], withOverride: true)), fn (int|string $line): bool => $line === $key[3] || str_starts_with((string) $line, "{$key[3]}."));
        }

        // Anything else that is no key is a plain string: staff's, or a sentence the sentence check names.
        return preg_match(self::TRANSLATION_KEY, $literal, $key) !== 1 || $this->sourceHas($key[1], $key[2]);
    }

    private function sourceHas(string $group, string $key): bool
    {
        foreach ([$this->langDirectory(), $this->frameworkLangPath()] as $directory) {
            $file = $directory.'/'.self::SOURCE_LOCALE."/{$group}.php";

            // A key may name a whole subtree, which __() hands back as an array.
            if (is_file($file) && array_any(array_keys($this->lines($file)), fn (int|string $line): bool => $line === $key || str_starts_with((string) $line, "{$key}."))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A package's source lines: its own, or as the app reads them, with the app's source override over them.
     *
     * @return array<string, mixed>
     */
    private function packageLines(string $namespace, string $group, bool $withOverride): array
    {
        $directories = [$this->packageLangPaths()[$namespace] ?? null, ...($withOverride ? [$this->langDirectory()."/vendor/{$namespace}"] : [])];
        $lines = [];

        foreach (array_filter($directories) as $directory) {
            $file = "{$directory}/".self::SOURCE_LOCALE."/{$group}.php";

            if (is_file($file)) {
                $lines = array_replace($lines, $this->lines($file));
            }
        }

        return $lines;
    }

    /** @return list<array{string, string, string, string}> namespace, locale, group and file of each lang/vendor override */
    private function overrideFiles(): array
    {
        $overrides = [];
        $vendor = $this->langDirectory().'/vendor';

        foreach ($this->phpFiles($vendor) as $file) {
            $parts = explode('/', substr($file, strlen($vendor) + 1, -strlen('.php')), 3);

            if (count($parts) === 3) {
                $overrides[] = [$parts[0], $parts[1], $parts[2], $file];
            }
        }

        return $overrides;
    }

    /** @return list<string> every group any language holds, `folder/group` for a nested one, sorted */
    private function translationGroups(): array
    {
        $groups = [];

        foreach ($this->translationLocales() as $locale) {
            $directory = $this->langDirectory().'/'.$locale;

            foreach ($this->phpFiles($directory) as $file) {
                $groups[] = substr($file, strlen($directory) + 1, -strlen('.php'));
            }
        }

        $groups = array_values(array_unique($groups));
        sort($groups);

        return $groups;
    }

    /** @return list<string> */
    private function otherLocales(): array
    {
        return array_values(array_diff($this->translationLocales(), [self::SOURCE_LOCALE]));
    }

    /**
     * @param  array<string, mixed>  $lines
     * @return array<string, mixed>
     */
    private function withoutIgnoredKeys(string $group, array $lines): array
    {
        return array_filter(
            $lines,
            fn (string $key): bool => ! array_any($this->ignoredKeys(), fn (string $prefix): bool => str_starts_with("{$group}.{$key}", $prefix)),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array<string, mixed> a group file's lines by dotted key, read once per test */
    private function lines(string $file): array
    {
        if (! isset($this->translationFiles[$file])) {
            $lines = require $file;
            $this->translationFiles[$file] = is_array($lines) ? Arr::dot($lines) : [];
        }

        return $this->translationFiles[$file];
    }

    /** @return list<string> */
    private function literals(string $source): array
    {
        preg_match_all(self::TRANSLATION_CALL, $source, $calls);
        preg_match_all(self::TRANSLATED_FAIL, $source, $fails);

        return [
            ...array_map(
                fn (string $single, string $double): string => stripcslashes($single !== '' ? $single : $double),
                $calls[1],
                $calls[2],
            ),
            ...array_map(stripcslashes(...), $fails[1]),
        ];
    }

    /** @return list<string> each name once, in the case Laravel fills :Name and :NAME from */
    private function placeholders(string $line): array
    {
        preg_match_all('~:[a-zA-Z_]+~', $line, $matches);
        $names = array_values(array_unique(array_map(function (string $placeholder): string {
            $name = substr($placeholder, 1);

            return ':'.(strtoupper($name) === $name ? strtolower($name) : lcfirst($name));
        }, $matches[0])));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function tags(string $line): array
    {
        preg_match_all('~</?[a-zA-Z][a-zA-Z0-9]*~', $line, $matches);
        $tags = $matches[0];
        sort($tags);

        return $tags;
    }

    private function isFrench(string $locale): bool
    {
        return preg_match('/^fr(?:[_-]|$)/', $locale) === 1;
    }

    /** @return list<string> */
    private function codeFiles(): array
    {
        $files = [];

        foreach (self::CODE_PATHS as $path) {
            $absolute = $this->translationBasePath().'/'.$path;
            $files = [...$files, ...(is_file($absolute) ? [$absolute] : $this->phpFiles($absolute))];
        }

        return $files;
    }

    /** @return list<string> */
    private function memberFacingFiles(): array
    {
        return array_values(array_filter(
            $this->codeFiles(),
            fn (string $file): bool => ! array_any($this->staffOnlyPaths(), fn (string $path): bool => str_starts_with($this->relative($file), $path)),
        ));
    }

    /** @return list<string> absolute paths, sorted */
    private function phpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        return array_keys(iterator_to_array(Finder::create()->files()->in($directory)->name('*.php')->sortByName()));
    }

    private function langDirectory(): string
    {
        if (! Container::getInstance()->bound('path.lang')) {
            $this->fail('No booted app to name its lang_path(): extend the app\'s TestCase.');
        }

        return lang_path();
    }

    private function frameworkLangPath(): string
    {
        return dirname((string) (new ReflectionClass(Translator::class))->getFileName()).'/lang';
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->translationBasePath().'/') ? substr($path, strlen($this->translationBasePath()) + 1) : $path;
    }
}
