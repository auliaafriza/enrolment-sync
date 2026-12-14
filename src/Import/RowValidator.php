<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRecord;

final class RowValidator
{
    private const ROLES = ['student', 'teacher', 'assistant'];
    private const STATUSES = ['active', 'suspended'];

    public function __construct(private readonly LocalTime $time = new LocalTime())
    {
    }

    public function validate(CsvRecord $record): ValidatedRow
    {
        $v = [];
        foreach (['email', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'] as $key) {
            $v[$key] = Text::clean($record->values[$key] ?? '');
        }
        $first = Text::displayName($record->values['first_name'] ?? '');
        $last = Text::displayName($record->values['last_name'] ?? '');

        // Problems are grouped by reason so the reported code follows a fixed precedence.
        $missing = [];
        $badEmail = [];
        $badDate = [];
        $order = [];

        if ($record->error !== null) {
            $missing[] = $record->error;
        }
        foreach (['first_name' => $first, 'last_name' => $last] + $v as $key => $value) {
            if ($value === '') {
                $missing[] = "{$key} is empty";
            }
        }
        foreach (['first_name' => $first, 'last_name' => $last] as $key => $value) {
            if (mb_strlen($value) > 100) {
                $missing[] = "{$key} is longer than 100 characters";
            }
        }

        $email = mb_strtolower($v['email'], 'UTF-8');
        if (
            $email !== ''
            && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false)
        ) {
            $badEmail[] = "email '{$email}' is not a valid address";
            $email = '';
        }

        $course = mb_strtoupper($v['course_code'], 'UTF-8');
        if (mb_strlen($course) > 100) {
            $missing[] = 'course_code is longer than 100 characters';
            $course = '';
        }

        // The brief has no code for an unknown role or status: there is no usable value.
        $role = strtolower($v['role']);
        if ($role !== '' && !in_array($role, self::ROLES, true)) {
            $missing[] = "role '{$role}' is not one of " . implode(', ', self::ROLES);
        }
        $status = strtolower($v['status']);
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            $missing[] = "status '{$status}' is not one of " . implode(', ', self::STATUSES);
        }

        $times = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $key) {
            $times[$key] = $v[$key] === '' ? null : $this->time->toUtc($v[$key]);
            if ($v[$key] !== '' && $times[$key] === null) {
                $badDate[] = "{$key} '{$v[$key]}' is not a valid local date and time (YYYY-MM-DDTHH:MM:SS, no offset)";
            }
        }
        if ($times['starts_at'] !== null && $times['ends_at'] !== null && $times['ends_at'] < $times['starts_at']) {
            $order[] = 'ends_at is before starts_at';
        }

        $reason = match (true) {
            $missing !== [] => Reason::MissingField,
            $badEmail !== [] => Reason::InvalidEmail,
            $badDate !== [] => Reason::BadDate,
            $order !== [] => Reason::EndsBeforeStart,
            default => null,
        };

        return new ValidatedRow(
            $reason,
            implode('; ', array_merge($missing, $badEmail, $badDate, $order)),
            $email !== '' ? $email : null,
            $first !== '' ? $first : null,
            $last !== '' ? $last : null,
            $course !== '' ? $course : null,
            $reason === null ? $role : null,
            $times['starts_at'],
            $times['ends_at'],
            $reason === null ? $status : null,
            $times['source_updated_at'],
        );
    }
}
