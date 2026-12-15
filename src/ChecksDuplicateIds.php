<?php

declare(strict_types=1);

namespace Testing;

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Stringable;

/**
 * An id names one element: a second one breaks `<label for>`, `aria-*` references, `#fragment` links and
 * getElementById(), which all find the first. The assertion parses a page as a browser does and names every id it
 * holds more than once.
 */
trait ChecksDuplicateIds
{
    /**
     * The first start tag of the markup, after any whitespace and comments: a doctype or text first matches nothing.
     * Possessive, so a long indent before text fails at once rather than exhausting PCRE's backtrack limit.
     */
    private const string FIRST_START_TAG = '/^(?:\s++|<!--.*?-->)*+<([a-z][a-z0-9-]*)/is';

    /** The start tags HTML's parser drops outside a table. */
    private const array TABLE_PARTS = ['caption', 'col', 'colgroup', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'];

    /**
     * Ids are compared exactly, case included, as HTML does. An empty `id=""` names nothing and is skipped. A
     * `<template>`'s content is not part of the document (the parser keeps it in a fragment of its own), so its ids are
     * not counted. Markup that starts with a table part (a component that renders a `<tr>`) is parsed inside a `<table>`,
     * as a `<template>` would: as a page, the parser drops a `<tr>` or `<td>` outside a table, ids and all.
     *
     * @param  TestResponse<*>|Stringable|string  $html  a response, a rendered view or component, or the markup itself
     */
    protected function assertNoDuplicateIds(TestResponse|Stringable|string $html): void
    {
        $markup = $html instanceof TestResponse ? self::responseMarkup($html) : (string) $html;
        $duplicates = self::duplicateIds(self::parsedPage($markup));

        if ($duplicates === []) {
            $this->addToAssertionCount(1);

            return;
        }

        $named = implode(', ', array_map(
            fn (int|string $id, int $count): string => "\"{$id}\" ({$count} times)",
            array_keys($duplicates),
            $duplicates,
        ));

        $this->fail("Each id names one element; these name more than one: {$named}.");
    }

    /** @param  TestResponse<*>  $response  a streamed one is read through streamedContent(), never taken as empty */
    private static function responseMarkup(TestResponse $response): string
    {
        $content = $response->getContent();

        return $content === false ? $response->streamedContent() : $content;
    }

    private static function parsedPage(string $markup): HTMLDocument
    {
        if (! self::startsWithTablePart($markup)) {
            return HTMLDocument::createFromString($markup, LIBXML_NOERROR);
        }

        $page = HTMLDocument::createEmpty();
        $table = $page->createElement('table');
        $page->append($table);
        $table->innerHTML = $markup;

        return $page;
    }

    /** A component that renders a row, a cell or a column, which a page would drop outside a table. */
    private static function startsWithTablePart(string $markup): bool
    {
        return preg_match(self::FIRST_START_TAG, $markup, $tag) === 1
            && in_array(strtolower($tag[1]), self::TABLE_PARTS, true);
    }

    /**
     * @return array<int|string, int> how many elements hold each id used more than once, in the order the page first
     *                                uses it (a numeric id such as "1" is an int key, as PHP keeps it)
     */
    private static function duplicateIds(HTMLDocument $page): array
    {
        $ids = [];

        /** @var Element $element */
        foreach ($page->querySelectorAll('[id]') as $element) {
            if ($element->id !== '') {
                $ids[] = $element->id;
            }
        }

        return array_filter(array_count_values($ids), fn (int $count): bool => $count > 1);
    }
}
