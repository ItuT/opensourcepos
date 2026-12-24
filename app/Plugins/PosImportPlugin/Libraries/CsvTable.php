<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Libraries;

/**
 * A CSV file exported from a POS list page, read into rows keyed by column
 * name.
 *
 * Column names are matched without regard to case or spacing, and columns the
 * export leaves unnamed (it ends every line with a comma, which makes an
 * empty last column) are dropped.
 */
final class CsvTable
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS  = 20000;

    /**
     * @param list<string>                                          $headers Normalized column names, in file order
     * @param list<array{line: int, values: array<string, string>}> $rows
     */
    private function __construct(
        public readonly array $headers,
        public readonly array $rows,
    ) {
    }

    public static function normalizeHeader(string $header): string
    {
        return strtolower(trim(preg_replace('/\s+/u', ' ', $header) ?? ''));
    }

    public static function fromFile(string $path): self
    {
        $size = is_file($path) ? filesize($path) : false;

        if ($size === false || $size === 0) {
            throw new ImportException('PosImportPlugin.error_empty_file');
        }

        if ($size > self::MAX_BYTES) {
            throw new ImportException('PosImportPlugin.error_file_too_large');
        }

        return self::fromString((string) file_get_contents($path));
    }

    public static function fromString(string $contents): self
    {
        // Spreadsheet programs add a byte-order mark and may save in the
        // Windows code page.
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (!mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $contents);
        rewind($stream);

        $firstLine = (string) fgets($stream);
        rewind($stream);
        $delimiter = self::detectDelimiter($firstLine);

        $headerCells = fgetcsv($stream, null, $delimiter, '"', '');
        if (!is_array($headerCells)) {
            fclose($stream);

            throw new ImportException('PosImportPlugin.error_empty_file');
        }

        // Column position => name, for the named columns only.
        $columns = [];

        foreach ($headerCells as $position => $cell) {
            $name = self::normalizeHeader((string) $cell);
            if ($name !== '' && !in_array($name, $columns, true)) {
                $columns[$position] = $name;
            }
        }

        if ($columns === []) {
            fclose($stream);

            throw new ImportException('PosImportPlugin.error_empty_file');
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;

            $values = [];

            foreach ($columns as $position => $name) {
                $values[$name] = trim((string) ($cells[$position] ?? ''));
            }

            if (implode('', $values) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);

                throw new ImportException('PosImportPlugin.error_too_many_rows', [(string) self::MAX_ROWS]);
            }

            $rows[] = ['line' => $line, 'values' => $values];
        }

        fclose($stream);

        return new self(array_values($columns), $rows);
    }

    public function hasColumn(string $name): bool
    {
        return in_array($name, $this->headers, true);
    }

    /**
     * The first of the given names that is a column of this file.
     *
     * @param list<string> $names
     */
    public function firstColumn(array $names): ?string
    {
        foreach ($names as $name) {
            if ($this->hasColumn($name)) {
                return $name;
            }
        }

        return null;
    }

    private static function detectDelimiter(string $headerLine): string
    {
        $best  = ',';
        $count = 0;

        foreach ([',', ';', "\t"] as $candidate) {
            $found = substr_count($headerLine, $candidate);
            if ($found > $count) {
                $best  = $candidate;
                $count = $found;
            }
        }

        return $best;
    }
}
