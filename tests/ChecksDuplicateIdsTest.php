<?php

declare(strict_types=1);

namespace Testing\Tests;

use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Testing\ChecksDuplicateIds;

/** The assertion on markup, a response and a rendered view, without an app. */
class ChecksDuplicateIdsTest extends TestCase
{
    use ChecksDuplicateIds;

    /** The first hit it was made for: a card and the field inside it, both `password`. */
    private const string CARD_AND_FIELD = <<<'HTML'
        <!DOCTYPE html>
        <section id="password" class="card">
            <label for="password">Password</label>
            <input id="password" name="password" type="password">
        </section>
        HTML;

    public function test_a_page_whose_every_id_is_its_own_passes_as_one_assertion(): void
    {
        $this->assertNoDuplicateIds('<main id="content"><form id="login"><input id="email"><input id="password"></form></main>');

        $this->assertSame(1, $this->numberOfAssertionsPerformed());
    }

    public function test_every_id_used_more_than_once_is_named_with_its_count_in_page_order(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Each id names one element; these name more than one: "password" (2 times), "email" (3 times).');

        $this->assertNoDuplicateIds(<<<'HTML'
            <div id="password"></div><p id="email"></p><p id="email"></p>
            <input id="password"><input id="email"><input id="name">
            HTML);
    }

    public function test_ids_that_differ_only_by_case_are_different_ids(): void
    {
        $this->assertNoDuplicateIds('<section id="Password"></section><input id="password"><input id="PASSWORD">');

        $this->assertSame(1, $this->numberOfAssertionsPerformed());
    }

    public function test_an_empty_id_names_nothing_and_is_skipped(): void
    {
        $this->assertNoDuplicateIds('<div id=""></div><div id=""></div><span id></span><span id></span>');

        $this->assertSame(1, $this->numberOfAssertionsPerformed());
    }

    public function test_a_templates_content_is_not_part_of_the_page(): void
    {
        $this->assertNoDuplicateIds('<div id="row"></div><template id="row-template"><div id="row"></div><div id="row"></div></template>');

        $this->assertSame(1, $this->numberOfAssertionsPerformed());
    }

    /** @return array<string, array{string}> an id beside one in content the page shows */
    public static function sharedContent(): array
    {
        return [
            'svg' => ['<span id="icon"></span><svg><symbol id="icon"></symbol></svg>'],
            'mathml' => ['<span id="icon"></span><math><mi id="icon">x</mi></math>'],
            'noscript' => ['<span id="icon"></span><noscript><img id="icon"></noscript>'],
        ];
    }

    #[DataProvider('sharedContent')]
    public function test_svg_mathml_and_noscript_ids_share_the_pages_ids(string $markup): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Each id names one element; these name more than one: "icon" (2 times).');

        $this->assertNoDuplicateIds($markup);
    }

    /** @return array<string, array{string}> a table-part component's markup, which a page drops outside a table */
    public static function tableParts(): array
    {
        return [
            'caption' => ['<caption id="link-1"></caption><caption id="link-1"></caption>'],
            'col' => ['<col id="link-1"><col id="link-1">'],
            'colgroup' => ['<colgroup id="link-1"><col id="link-1"></colgroup>'],
            'tbody' => ['<tbody id="link-1"><tr id="link-1"></tr></tbody>'],
            'td, after a comment' => ['<!-- cells --><td id="link-1"></td><td id="link-1"></td>'],
            'tfoot' => ['<tfoot id="link-1"><tr><td id="link-1"></td></tr></tfoot>'],
            'th, in capitals' => ['<TH id="link-1"></TH><th id="link-1"></th>'],
            'thead' => ['<thead id="link-1"><tr><th id="link-1"></th></tr></thead>'],
            'tr, after whitespace' => ["\n    <tr id=\"link-1\"><td>One</td></tr>\n    <tr id=\"link-1\"><td>Two</td></tr>\n"],
        ];
    }

    #[DataProvider('tableParts')]
    public function test_markup_that_starts_with_a_table_part_is_parsed_inside_a_table(string $markup): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Each id names one element; these name more than one: "link-1" (2 times).');

        $this->assertNoDuplicateIds($markup);
    }

    /** A deep Blade indent before text: the table-part check fails at once, not at PCRE's backtrack limit. */
    public function test_a_long_indent_before_text_is_checked_as_a_page(): void
    {
        $this->assertNoDuplicateIds(str_repeat("\n    ", 100).'Signed in <span id="user"></span>');

        $this->assertSame(PREG_NO_ERROR, preg_last_error());
    }

    public function test_a_responses_page_is_checked(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Each id names one element; these name more than one: "password" (2 times).');

        $this->assertNoDuplicateIds(TestResponse::fromBaseResponse(new Response(self::CARD_AND_FIELD)));
    }

    public function test_a_streamed_responses_page_is_checked_not_taken_as_empty(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Each id names one element; these name more than one: "password" (2 times).');

        $this->assertNoDuplicateIds(TestResponse::fromBaseResponse(new StreamedResponse(function (): void {
            echo self::CARD_AND_FIELD;
        })));
    }

    public function test_a_rendered_view_or_component_is_checked(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Each id names one element; these name more than one: "password" (2 times).');

        $this->assertNoDuplicateIds(new HtmlString(self::CARD_AND_FIELD));
    }
}
