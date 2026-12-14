<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Import\LocalTime;
use EnrolmentSync\Import\Text;

final class ParsingTest extends DatabaseTestCase
{
    public function testReadsQuotingDelimitersBomAndBlankLines(): void
    {
        $header = str_replace(',', ';', self::HEADER);
        $file = $this->file("\xEF\xBB\xBF{$header}\r\n\r\n"
            . "a@x.com;\"Ana;\nMaria\";\"Say \"\"hi\"\"\";6'2\" tall;student;;;;\r\n\r\n");

        $records = iterator_to_array((new CsvReader())->read($file));

        self::assertSame([2], array_keys($records), 'blank lines are counted but not reported');
        self::assertSame("Ana;\nMaria", $records[2]->values['first_name']);
        self::assertSame('Say "hi"', $records[2]->values['last_name']);
        self::assertSame('6\'2" tall', $records[2]->values['course_code']);
        self::assertNull($records[2]->error);
    }

    public function testDaylightSavingInAuckland(): void
    {
        $time = new LocalTime();
        $utc = static fn (string $local): ?string => ($t = $time->toUtc($local)) === null
            ? null
            : gmdate('Y-m-d H:i', $t);

        self::assertSame('2026-01-14 20:00', $utc('2026-01-15T09:00:00'), 'summer, +13');
        self::assertSame('2026-06-14 21:00', $utc('2026-06-15T09:00:00'), 'winter, +12');
        self::assertNull($utc('2026-09-27T02:30:00'), 'skipped when clocks go forward');
        self::assertSame('2026-04-04 13:30', $utc('2026-04-05T02:30:00'), 'occurs twice: first wins');
        self::assertNull($utc('2026-03-01T09:00:00+13:00'), 'offsets are not part of the format');
        self::assertNull($utc('01/03/2026 09:00'));
    }

    public function testNamesKeepDeliberateCasing(): void
    {
        self::assertSame('McDonald', Text::displayName('McDonald'));
        self::assertSame('van der Berg', Text::displayName(' van  der Berg '));
        self::assertSame("Sean O'Neil-Smith", Text::displayName("SEAN O'NEIL-SMITH"));
        self::assertSame('Émilie', Text::displayName("E\u{0301}MILIE"));
        self::assertSame('José', Text::displayName("Jos\xE9"), 'Windows-1252 input');
    }
}
