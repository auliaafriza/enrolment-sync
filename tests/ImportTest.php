<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\ImportError;
use EnrolmentSync\Import\Options;

final class ImportTest extends DatabaseTestCase
{
    public function testReasonCodesAgainstAnEmptyDatabaseWithoutASchema(): void
    {
        $file = $this->csv(
            $this->row(),
            $this->row(),                                                              // 2 duplicate
            $this->row(['source_updated_at' => '2026-01-01T08:00:00']),                // 3 older repeat
            $this->row(['source_updated_at' => '2026-05-01T08:00:00']),                // 4 newer repeat still loses
            $this->row(['email' => 'bo@example.com']),                                 // 5 conflict
            $this->row(['email' => 'BO@example.com', 'role' => 'teacher']),             // 6 conflict
            $this->row(['email' => 'bo@example.com']),                                 // 7 conflict, not duplicate
            $this->row(['email' => 'nope']),
            $this->row(['last_name' => '']),
            $this->row(['starts_at' => '2026-02-30T09:00:00']),
            $this->row(['ends_at' => '2026-01-01T09:00:00']),
            $this->row(['email' => 'cy@example.com', 'role' => 'tutor']),
            $this->row(['email' => 'di@example.com']),
            $this->row(['email' => 'di@example.com', 'role' => 'teacher', 'ends_at' => 'soon']),
        );

        [, $rows] = $this->import($file, new Options(apply: false));

        self::assertSame([
            1 => 'create ok',
            2 => 'skip duplicate_in_file',
            3 => 'skip stale_source',
            4 => 'skip duplicate_in_file',
            5 => 'conflict role_conflict_in_file',
            6 => 'conflict role_conflict_in_file',
            7 => 'conflict role_conflict_in_file',
            8 => 'skip invalid_email',
            9 => 'skip missing_field',
            10 => 'skip bad_date',
            11 => 'skip ends_before_start',
            12 => 'skip missing_field',
            13 => 'create ok',
            14 => 'skip bad_date', // an invalid row takes no part in the role conflict check
        ], $this->verdicts($rows));
    }

    public function testPreviewWritesNothing(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row()));
        $before = $this->snapshot();

        $this->import(
            $this->csv($this->row(['status' => 'suspended']), $this->row(['email' => 'new@example.com'])),
            new Options(apply: false),
        );

        self::assertSame($before, $this->snapshot());
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $this->createSchema();
        $file = $this->csv(
            $this->row(),
            $this->row(['course_code' => 'MA200', 'first_name' => 'Anna', 'source_updated_at' => '2026-02-02T08:00:00']),
            $this->row(['email' => 'bo@example.com']),
        );
        $this->import($file);
        $before = $this->snapshot();

        [$summary] = $this->import($file);

        self::assertSame(3, $summary->actions['unchanged']);
        self::assertSame($before, $this->snapshot(), 'no row may even be rewritten');
    }

    public function testOlderDataNeverOverwritesStoredData(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row(['source_updated_at' => '2026-03-01T08:00:00'])));
        $before = $this->snapshot();

        [, $rows] = $this->import($this->csv($this->row([
            'first_name' => 'Old', 'status' => 'suspended', 'source_updated_at' => '2026-01-01T08:00:00',
        ])));

        self::assertSame([1 => 'skip stale_source'], $this->verdicts($rows));
        self::assertSame($before, $this->snapshot());
    }

    public function testAnOlderRowForAnotherCourseDoesNotRenameThePerson(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row(['first_name' => 'Newname', 'source_updated_at' => '2026-03-01T08:00:00'])));

        $this->import($this->csv(
            $this->row(['first_name' => 'Newname', 'source_updated_at' => '2026-03-01T08:00:00']),
            $this->row(['course_code' => 'MA200', 'first_name' => 'Oldname', 'source_updated_at' => '2026-01-01T08:00:00']),
        ));

        self::assertSame(['Newname', 'Newname'], array_column($this->snapshot(), 'first_name'));
    }

    public function testStoresNormalisedValuesAndUtc(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row([
            'email' => '  Ana@Example.COM ',
            'first_name' => '  MARY-JANE ',
            'last_name' => "o\u{2019}brien",
            'course_code' => 'cs101',
            'role' => 'Student',
        ])));

        $stored = $this->snapshot()[0];
        self::assertSame(
            ['ana@example.com', 'Mary-Jane', "O'Brien", 'CS101', 'student', '2026-02-28 20:00:00+00'],
            [
                $stored['email'], $stored['first_name'], $stored['last_name'], $stored['course_code'],
                $stored['role'], $this->db->query("SELECT starts_at AT TIME ZONE 'UTC' FROM enrolments")
                    ->fetchColumn() . '+00',
            ],
        );
    }

    public function testRoleChangeAndNameChangeAreReportedAsUpdates(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row()));

        [, $rows] = $this->import($this->csv($this->row([
            'first_name' => 'Anya', 'role' => 'teacher', 'source_updated_at' => '2026-03-01T08:00:00',
        ])));

        self::assertSame([1 => 'update ok'], $this->verdicts($rows));
        self::assertSame(['student', 'teacher'], $rows[1]->changes['role']);
        self::assertSame(['Ana', 'Anya'], $rows[1]->changes['first_name']);
    }

    public function testEnrolmentsAbsentFromTheFileAreSuspendedAndCanReturn(): void
    {
        $this->createSchema();
        $both = $this->csv($this->row(), $this->row(['email' => 'bo@example.com']));
        $onlyAna = $this->csv($this->row());
        $this->import($both);

        [$kept] = $this->import($onlyAna, new Options(apply: true, suspendMissing: false));
        self::assertSame(0, $kept->suspensions);

        [$summary] = $this->import($onlyAna);
        self::assertSame(1, $summary->suspensions);
        self::assertSame(['active', 'suspended'], array_column($this->snapshot(), 'status'));
        self::assertSame(0, $this->import($onlyAna)[0]->suspensions, 'idempotent');

        $this->import($both);
        self::assertSame(['active', 'active'], array_column($this->snapshot(), 'status'));
    }

    public function testRejectedRowsAndEmptyFilesDoNotSuspendAnyone(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row(), $this->row(['email' => 'bo@example.com'])));

        // Bo's row is broken, but Bo is still mentioned.
        [$broken] = $this->import($this->csv(
            $this->row(),
            $this->row(['email' => 'bo@example.com', 'ends_at' => 'x']),
        ));
        [$empty] = $this->import($this->csv());

        self::assertSame(0, $broken->suspensions);
        self::assertSame(0, $empty->suspensions);
    }

    public function testApplyRefusesAnOutOfDatePreview(): void
    {
        $this->createSchema();
        $file = $this->csv($this->row());
        [$preview] = $this->import($file, new Options(apply: false));
        $this->import($this->csv($this->row(['status' => 'suspended', 'source_updated_at' => '2026-01-01T08:00:00'])));

        try {
            $this->import($file, new Options(apply: true, expectedFingerprint: $preview->fingerprint));
            self::fail('expected a refusal');
        } catch (ImportError $e) {
            self::assertSame(ImportError::STALE_PREVIEW, $e->kind);
        }
        self::assertSame('suspended', $this->snapshot()[0]['status']);
    }

    public function testAMalformedFileAppliesNothing(): void
    {
        $this->createSchema();
        $file = $this->csv($this->row(), '"unterminated,' . $this->row(['email' => 'bo@example.com']));

        try {
            $this->import($file);
            self::fail('expected a refusal');
        } catch (ImportError $e) {
            self::assertStringContainsString('unterminated', $e->getMessage());
        }
        self::assertSame([], $this->snapshot());
    }

    public function testAStrayQuoteCannotSilentlySwallowFollowingRows(): void
    {
        $this->createSchema();
        $ana = $this->row();
        $bo = $this->row(['email' => 'bo@example.com']);
        $cy = $this->row(['email' => 'cy@example.com']);
        $this->import($this->csv($ana, $bo, $cy));
        $before = $this->snapshot();

        // The quote opened on Bo's row is closed by one on Cy's, merging the two.
        $broken = $this->csv($ana, str_replace(',Lee,', ',"Lee,', $bo), str_replace(',Lee,', ',Lee",', $cy));

        try {
            $this->import($broken);
            self::fail('expected a refusal');
        } catch (ImportError $e) {
            self::assertStringContainsString('data row 2', $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testMultiLineNotesAreAllowedButSwallowedRowsAreNot(): void
    {
        $header = self::HEADER . ",notes\n";
        $ok = $this->file($header . $this->row() . ",\"moved campus,\nconfirm\"\n");
        $broken = $this->file($header . $this->row() . ",\"oops\n"
            . $this->row(['email' => 'bo@example.com']) . ",\n"
            . $this->row(['email' => 'cy@example.com']) . ",end\"\n");
        $this->createSchema();

        self::assertSame(1, $this->import($ok)[0]->actions['create']);
        $this->expectException(ImportError::class);
        $this->import($broken);
    }
}
