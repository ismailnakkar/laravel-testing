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

/**
 * An app's translation checks, as PHPUnit tests on the class that uses this: every language holds every line of the
 * source language with the same placeholders, markup and plural branches; a package override rewords only lines the
 * package has; every key the code names exists; member-facing code names keys, as single-quoted literals, never
 * sentences; French keeps its no-break spaces and no other language holds one.
 *
 * The class says its languages in translationLocales(); every other hook has a default.
 */
trait ChecksTranslations
{
    /** `group.key` or `folder/group.nested.key`, as in lang/en/folder/group.php. */
    private const string TRANSLATION_KEY = '~^([a-z0-9_/-]+)\.([a-z0-9_.-]+)$~';

    /** `package::group.key`: a package's own line. */
    private const string PACKAGE_TRANSLATION_KEY = '~^([a-z0-9-]+)::([a-z0-9_/-]+)\.([a-z0-9_.-]+)$~';

    /** The string literal passed first to __(), trans_choice() or @lang(), single- or double-quoted. */
    private const string TRANSLATION_CALL = '~(?:__|trans_choice|@lang)\(\s*(?:\'((?:\\\\.|[^\'\\\\])*)\'|"((?:\\\\.|[^"\\\\$])*)")~';

    /** A key the literal scan cannot read: double-quoted, concatenated, or a validation $fail() translated later. */
    private const string UNSCANNABLE_KEY = '/(?:__|trans_choice)\(\s*(?:"|\'[^\']*\'\s*\.)|\$fail\(\s*\'(?![a-z-]+\.[a-z0-9_.-]+\')[^\']*\'\s*\)\s*->translate\(/';

    /** A plain space where French typography wants a no-break one: before ; ! ? » and a colon that starts no placeholder, after «. */
    private const string FRENCH_PLAIN_SPACE = '/ [;!?»]| :(?![a-zA-Z_])|« /u';

    private const string NO_BREAK_SPACE = "\u{00A0}";

    /** Enough counts to meet every plural form MessageSelector knows. */
    private const int PLURAL_PROBE_LIMIT = 200;

    /** @var array<string, array<string, mixed>> */
    private array $translationFiles = [];

    /** @return list<string> every language the app ships, the source language included */
    abstract protected function translationLocales(): array;

    /** The language every other one is checked against. */
    protected function sourceLocale(): string
    {
        return 'en';
    }

    /** The project's root: the Composer root package's directory. */
    protected function translationBasePath(): string
    {
        return (string) realpath(InstalledVersions::getRootPackage()['install_path']);
    }

    protected function langPath(): string
    {
        return $this->translationBasePath().'/lang';
    }

    /** @return list<string> directories and files, from the project's root, whose code is scanned for keys */
    protected function translatedCodePaths(): array
    {
        return ['app', 'resources/views'];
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

    /**
     * Each translation namespace an override in lang/vendor names, and its package's lang directory. By default the
     * booted app's translator says; a class without an app lists them.
     *
     * @return array<string, string>
     */
    protected function packageLangPaths(): array
    {
        $container = Container::getInstance();

        if (! $container->bound('translator')) {
            $this->fail('No booted app to name the packages\' lang directories: extend the app\'s TestCase, or list them in packageLangPaths().');
        }

        return $container->make('translator')->getLoader()->namespaces();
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
        $source = $this->sourceLocale();
        $sourceDirectory = $this->langPath().'/'.$source;
        $problems = [];

        foreach ($this->phpFiles($sourceDirectory) as $sourceFile) {
            $group = substr($sourceFile, strlen($sourceDirectory) + 1, -strlen('.php'));

            if (in_array($group, $this->sourceOnlyGroups(), true)) {
                continue;
            }

            $sourceLines = $this->withoutIgnoredKeys($group, $this->lines($sourceFile));

            foreach ($this->otherLocales() as $locale) {
                $file = $this->langPath()."/{$locale}/{$group}.php";

                if (! is_file($file)) {
                    $problems[] = "{$this->relative($file)} is missing";

                    continue;
                }

                $lines = $this->withoutIgnoredKeys($group, $this->lines($file));

                foreach (array_keys(array_diff_key($sourceLines, $lines)) as $key) {
                    $problems[] = "{$this->relative($file)}: [{$key}] is missing";
                }

                // The source file may override only a few of the framework's lines; the rest are the framework's.
                foreach (array_keys(array_diff_key($lines, $sourceLines)) as $key) {
                    if (! $this->sourceHas($group, (string) $key)) {
                        $problems[] = "{$this->relative($file)}: [{$key}] is not in {$source}";
                    }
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

        if ($overrides === []) {
            return [];
        }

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

            if ($locale !== $this->sourceLocale()) {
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
                $translated = $this->langPath()."/vendor/{$namespace}/{$other}/{$group}.php";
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
            ...(glob($this->langPath().'/*/*.php') ?: []),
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
                ...$this->phpFiles($this->langPath().'/'.$locale),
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

            if (! is_string($line) || trim($line) === '') {
                $problems[] = "{$where}: [{$key}] is empty";
            } elseif (! is_string($source)) {
                $problems[] = "{$where}: [{$key}] is a line where {$this->sourceLocale()} has a group";
            } elseif ($this->placeholders($line) !== $this->placeholders($source)) {
                $problems[] = "{$where}: [{$key}] has other placeholders than {$this->sourceLocale()}";
            } elseif ($this->tags($line) !== $this->tags($source)) {
                $problems[] = "{$where}: [{$key}] has other markup than {$this->sourceLocale()}";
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
        foreach ([$this->langPath()."/{$this->sourceLocale()}/{$group}.php", $this->frameworkLangPath()."/{$this->sourceLocale()}/{$group}.php"] as $file) {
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
        $directories = [$this->packageLangPaths()[$namespace] ?? null, ...($withOverride ? [$this->langPath()."/vendor/{$namespace}"] : [])];
        $lines = [];

        foreach (array_filter($directories) as $directory) {
            $file = "{$directory}/{$this->sourceLocale()}/{$group}.php";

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
        $vendor = $this->langPath().'/vendor';

        foreach ($this->phpFiles($vendor) as $file) {
            $parts = explode('/', substr($file, strlen($vendor) + 1, -strlen('.php')), 3);

            if (count($parts) === 3) {
                $overrides[] = [$parts[0], $parts[1], $parts[2], $file];
            }
        }

        return $overrides;
    }

    /** @return list<string> */
    private function otherLocales(): array
    {
        return array_values(array_diff($this->translationLocales(), [$this->sourceLocale()]));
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
        preg_match_all(self::TRANSLATION_CALL, $source, $matches);

        return array_map(
            fn (string $single, string $double): string => stripcslashes($single !== '' ? $single : $double),
            $matches[1],
            $matches[2],
        );
    }

    /** @return list<string> */
    private function placeholders(string $line): array
    {
        preg_match_all('~:[a-zA-Z_]+~', $line, $matches);
        $names = array_values(array_unique($matches[0]));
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

        foreach ($this->translatedCodePaths() as $path) {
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

    private function frameworkLangPath(): string
    {
        return dirname((string) (new ReflectionClass(Translator::class))->getFileName()).'/lang';
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->translationBasePath().'/') ? substr($path, strlen($this->translationBasePath()) + 1) : $path;
    }
}
