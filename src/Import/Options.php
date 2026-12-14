<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class Options
{
    /**
     * @param bool    $apply               false = preview only; nothing is written
     * @param bool    $suspendMissing      suspend active enrolments that the file does not mention
     * @param ?string $expectedFingerprint apply only if the plan still matches this preview
     */
    public function __construct(
        public readonly bool $apply = false,
        public readonly bool $suspendMissing = true,
        public readonly ?string $expectedFingerprint = null,
    ) {
    }
}
