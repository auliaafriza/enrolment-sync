<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class RowResult
{
    /**
     * @param array<string, array{?string, ?string}> $changes field => [old, new], for updates
     * @param array<string, string>                  $raw     the row as it appeared in the file
     */
    public function __construct(
        public readonly int $line,
        public readonly string $action,
        public readonly string $reason,
        public readonly string $detail,
        public readonly array $changes,
        public readonly array $raw,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        // An empty change set must still be a JSON object, not a list.
        return ['changes' => (object) $this->changes] + get_object_vars($this);
    }
}
