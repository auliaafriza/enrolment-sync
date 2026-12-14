<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class Summary
{
    /**
     * @param array<string, int> $actions  rows per action
     * @param array<string, int> $reasons  rows per reason code
     * @param list<string>       $warnings
     */
    public function __construct(
        public readonly bool $applied,
        public readonly int $rows,
        public readonly array $actions,
        public readonly array $reasons,
        public readonly int $suspensions,
        public readonly string $fingerprint,
        public readonly array $warnings,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
