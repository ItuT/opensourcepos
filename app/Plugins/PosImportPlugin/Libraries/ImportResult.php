<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Libraries;

/**
 * What one import did, row by row where it matters.
 */
final class ImportResult
{
    public int $created = 0;
    public int $updated = 0;

    /**
     * Rows that were not imported.
     *
     * @var list<array{line: int, message: string}>
     */
    public array $skipped = [];

    /**
     * Rows that were imported with something left out.
     *
     * @var list<array{line: int, message: string}>
     */
    public array $warnings = [];

    public function __construct(public readonly string $kind)
    {
    }

    public function skip(int $line, string $message): void
    {
        $this->skipped[] = ['line' => $line, 'message' => $message];
    }

    public function warn(int $line, string $message): void
    {
        $this->warnings[] = ['line' => $line, 'message' => $message];
    }
}
