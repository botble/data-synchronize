<?php

namespace Botble\DataSynchronize\Tests\Unit;

use Botble\DataSynchronize\Supports\SpreadsheetFormula;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SpreadsheetFormulaTest extends TestCase
{
    #[DataProvider('formulas')]
    public function test_text_that_runs_as_a_formula_is_prefixed_and_restored(string $text): void
    {
        $this->assertSame("'" . $text, SpreadsheetFormula::neutralize($text));
        $this->assertSame($text, SpreadsheetFormula::restore("'" . $text));
    }

    public static function formulas(): array
    {
        return array_map(fn (string $text) => [$text], [
            '=1+1', '=HYPERLINK("x")', '+cmd', '-1+A1', '@SUM(A1)', "\t=1", "\r=1", '-1e5', "+84\n", '+84 [90]', '=',
        ]);
    }

    #[DataProvider('plainTexts')]
    public function test_other_text_is_left_alone(string $text): void
    {
        $this->assertSame($text, SpreadsheetFormula::neutralize($text));
        $this->assertSame($text, SpreadsheetFormula::restore($text));
    }

    public static function plainTexts(): array
    {
        return array_map(fn (string $text) => [$text], [
            '', 'a=b', '-', '-5.2', '+84 (90) 123-456', '0901234567', ' =1', "'quoted'", "'-5", "'", 'https://example.com/?a=1',
        ]);
    }
}
