<?php

namespace Botble\DataSynchronize\Supports;

/**
 * Keeps text that visitors typed from running as a formula when an exported file is opened
 * (OWASP "CSV injection").
 */
class SpreadsheetFormula
{
    /**
     * Prefix text a spreadsheet app would run as a formula with a single quote. A phone or a plain
     * number (`+84 (90) 123-456`, `-5.2`) is left as it is.
     */
    public static function neutralize(string $text): string
    {
        if (! preg_match('/\A[=+\-@\t\r]/', $text) || preg_match('/\A[+\-][0-9+\-. ()]*\z/', $text)) {
            return $text;
        }

        return "'" . $text;
    }

    /**
     * The text neutralize() was given, so that an exported file imports back unchanged.
     */
    public static function restore(string $text): string
    {
        if (! str_starts_with($text, "'")) {
            return $text;
        }

        $original = substr($text, 1);

        return static::neutralize($original) === $text ? $original : $text;
    }
}
