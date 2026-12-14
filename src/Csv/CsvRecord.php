<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

final class CsvRecord
{
    /** @param array<string, string> $values raw values keyed by lower-cased column name */
    public function __construct(
        public readonly array $values,
        public readonly ?string $error = null,
    ) {
    }
}
