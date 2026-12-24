<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Tests;

use App\Plugins\PosImportPlugin\Libraries\NumberParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class NumberParserTest extends TestCase
{
    #[DataProvider('provideDecimalSeparatorIsWorkedOutFromTheWholeFile')]
    public function testDecimalSeparatorIsWorkedOutFromTheWholeFile(array $samples, string $expected): void
    {
        $this->assertSame($expected, NumberParser::detectDecimalSeparator($samples));
    }

    public static function provideDecimalSeparatorIsWorkedOutFromTheWholeFile(): iterable
    {
        return [
            'comma decimals, space thousands' => [['R 20,00', "R 28\u{00A0}601,00", 'R 0,00'], ','],
            'dot decimals, comma thousands'   => [['$20.00', '$28,601.00'], '.'],
            'dot thousands, comma decimals'   => [['1.234,56'], ','],
            'repeated comma groups thousands' => [['1,234,567'], '.'],
            'whole numbers only'              => [['5', '140', '0'], '.'],
            'only ambiguous cells'            => [['1,500', '2,000'], '.'],
            'one clear cell decides the file' => [['1,500', '12,5', '2,000'], ','],
            'nothing numeric'                 => [['-', '', 'n/a'], '.'],
        ];
    }

    #[DataProvider('provideParsesNumbersAsTheOtherPosPrintedThem')]
    public function testParsesNumbersAsTheOtherPosPrintedThem(string $raw, string $separator, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, NumberParser::parse($raw, $separator), 0.00001);
    }

    public static function provideParsesNumbersAsTheOtherPosPrintedThem(): iterable
    {
        return [
            'currency, no-break space'   => ["R 28\u{00A0}601,00", ',', 28601.00],
            'currency, plain space'      => ['R 1 230,00', ',', 1230.00],
            'narrow no-break space'      => ["1\u{202F}250,50", ',', 1250.50],
            'dollar format'              => ['$28,601.50', '.', 28601.50],
            'whole number'               => ['140', ',', 140.0],
            'comma decimal quantity'     => ['12,5', ',', 12.5],
            'three decimals, comma file' => ['1,500', ',', 1.5],
            'three digits, dot file'     => ['1,500', '.', 1500.0],
            'negative'                   => ['-3,00', ',', -3.0],
            'negative after the symbol'  => ['R -3,00', ',', -3.0],
            'unicode minus'              => ["\u{2212}3.00", '.', -3.0],
            'accounting negative'        => ['(12,50)', ',', -12.5],
            'percent'                    => ['15,00%', ',', 15.0],
            'zero'                       => ['R 0,00', ',', 0.0],
        ];
    }

    #[DataProvider('provideTextWithNoNumberInItIsNotANumber')]
    public function testTextWithNoNumberInItIsNotANumber(string $raw): void
    {
        $this->assertNull(NumberParser::parse($raw, ','));
    }

    public static function provideTextWithNoNumberInItIsNotANumber(): iterable
    {
        return [[''], ['   '], ['-'], ['n/a'], ['R'], ['1,2,3'], [',']];
    }
}
