<?php

declare(strict_types=1);

namespace Testing;

/** A piece of JavaScript written into a view instead of a script file, as ChecksInlineScripts names it. */
enum InlineScript: string
{
    /** A <script> with a body: neither `src` nor JSON-LD data. */
    case scriptElement = 'inline <script>';

    /** An event-handler attribute (`onclick=`, quoted or not: `onchange=this.form.submit()` runs just the same). */
    case handlerAttribute = 'on* attribute';

    case javaScriptUrl = 'javascript: URL';

    public function pattern(): string
    {
        return match ($this) {
            self::scriptElement => '/<script\b(?![^>]*\bsrc=)(?![^>]*ld\+json)[^>]*>/i',
            self::handlerAttribute => '/\son[a-z]+\s*=/i',
            self::javaScriptUrl => '/javascript:/i',
        };
    }
}
