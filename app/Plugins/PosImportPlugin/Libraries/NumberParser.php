<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Libraries;

/**
 * Reads numbers the way another POS printed them.
 *
 * An exported table carries display text, formatted for whatever locale that
 * POS runs in: "R 28 601,00" in one place, "$28,601.00" in another. The text
 * alone cannot always say which mark is the decimal one ("1,500" is fifteen
 * hundred or one and a half), so the mark is worked out once per file from
 * the cells that are unambiguous, then applied to every cell.
 */
final class NumberParser
{
    /**
     * @param list<string> $samples Cells from the file's number columns
     *
     * @return string ',' or '.'
     */
    public static function detectDecimalSeparator(array $samples): string
    {
        $votes = [',' => 0, '.' => 0];

        foreach ($samples as $sample) {
            $text = preg_replace('/[^0-9,.]/u', '', $sample) ?? '';

            $lastComma = strrpos($text, ',');
            $lastDot   = strrpos($text, '.');

            if ($lastComma === false && $lastDot === false) {
                continue;
            }

            // Both marks present: the later one is the decimal mark.
            if ($lastComma !== false && $lastDot !== false) {
                $votes[$lastComma > $lastDot ? ',' : '.']++;

                continue;
            }

            $mark  = $lastComma !== false ? ',' : '.';
            $other = $mark === ',' ? '.' : ',';

            // Repeated, so it groups thousands.
            if (substr_count($text, $mark) > 1) {
                $votes[$other]++;

                continue;
            }

            // Exactly three digits after a single mark could be either.
            $digitsAfter = strlen($text) - (int) strrpos($text, $mark) - 1;
            if ($digitsAfter !== 3) {
                $votes[$mark]++;
            }
        }

        return $votes[','] > $votes['.'] ? ',' : '.';
    }

    /**
     * @return float|null null when the text holds no number
     */
    public static function parse(string $raw, string $decimalSeparator): ?float
    {
        $text = trim($raw);

        if ($text === '') {
            return null;
        }

        $negative = preg_match('/^\s*\(.*\)\s*$/u', $text) === 1
            || preg_match('/^[^0-9]*[-\x{2212}]/u', $text) === 1;

        $text = preg_replace('/[^0-9,.]/u', '', $text) ?? '';
        $text = str_replace($decimalSeparator === ',' ? '.' : ',', '', $text);
        $text = str_replace(',', '.', $text);

        // A second decimal mark means this was not a number in that format.
        if ($text === '' || $text === '.' || substr_count($text, '.') > 1) {
            return null;
        }

        $value = (float) $text;

        return $negative ? -$value : $value;
    }
}
