<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * A normalised row. When $reason is set the row was rejected, and only the fields that
 * were individually valid are filled in.
 */
final class ValidatedRow
{
    public function __construct(
        public readonly ?Reason $reason,
        public readonly string $detail,
        public readonly ?string $email,
        public readonly ?string $firstName,
        public readonly ?string $lastName,
        public readonly ?string $courseCode,
        public readonly ?string $role,
        public readonly ?int $startsAt,
        public readonly ?int $endsAt,
        public readonly ?string $status,
        public readonly ?int $sourceUpdatedAt,
    ) {
    }
}
