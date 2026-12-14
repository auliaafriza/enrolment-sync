<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RowResult;

/** The rows somebody has to fix: invalid ones and role conflicts. Repeats and stale rows are not errors. */
final class RejectsCsv
{
    private const COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    /** @param resource $handle */
    public function __construct(private $handle)
    {
        $this->put([...self::COLUMNS, 'line', 'reason', 'message']);
    }

    public function add(RowResult $row): void
    {
        $needsFixing = $row->action === 'conflict'
            || ($row->action === 'skip' && !in_array(
                $row->reason,
                [Reason::DuplicateInFile->value, Reason::StaleSource->value],
                true,
            ));
        if (!$needsFixing) {
            return;
        }
        $values = array_map(static fn (string $c): string => $row->raw[$c] ?? '', self::COLUMNS);
        $this->put([...$values, (string) $row->line, $row->reason, $row->detail]);
    }

    /** @param list<string> $fields */
    private function put(array $fields): void
    {
        // A leading =, +, - or @ would run as a formula when opened in a spreadsheet.
        $safe = array_map(
            static fn (string $f): string => preg_match('/^[=+\-@\t\r]/', $f) === 1 ? "'{$f}" : $f,
            $fields,
        );
        fputcsv($this->handle, $safe, ',', '"', '');
    }
}
