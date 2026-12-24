<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Libraries;

use RuntimeException;

/**
 * A file that cannot be imported at all. The message is a language key plus
 * arguments, so it can be shown to the person who uploaded the file.
 */
final class ImportException extends RuntimeException
{
    /**
     * @param list<string> $arguments
     */
    public function __construct(
        public readonly string $languageKey,
        public readonly array $arguments = [],
    ) {
        parent::__construct($languageKey);
    }
}
