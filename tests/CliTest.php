<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

final class CliTest extends DatabaseTestCase
{
    public function testDryRunPrintsExactlyTheRequiredJson(): void
    {
        [$code, $out] = $this->sync('import', '--file', $this->csv($this->row()), '--dry-run', '--format=json');

        self::assertSame(0, $code);
        self::assertSame('{"rows":[{"line":1,"action":"create","reason":"ok"}]}' . "\n", $out);
        self::assertFalse((bool) $this->db->query("SELECT to_regclass('users') IS NOT NULL")->fetchColumn());
    }

    public function testEmptyFileStillPrintsValidJson(): void
    {
        [, $out] = $this->sync('import', '--file', $this->csv(), '--dry-run', '--format=json');

        self::assertSame('{"rows":[]}' . "\n", $out);
    }

    public function testExitCodes(): void
    {
        [$code, , $err] = $this->sync('import', '--file', '/no/such/file.csv', '--dry-run');
        self::assertSame(1, $code);
        self::assertStringContainsString('Cannot read file', $err);

        self::assertSame(2, $this->sync('import')[0]);
        self::assertSame(2, $this->sync('import', '--file')[0]);
        self::assertSame(2, $this->sync('import', '--file', 'x', '--format=xml')[0]);
        self::assertSame(2, $this->sync('import', '--file', 'x', '--dryrun')[0]);
        self::assertSame(2, $this->sync()[0]);
    }

    public function testImportBeforeCreateSchemaExplainsWhatToDo(): void
    {
        [$code, , $err] = $this->sync('import', '--file', $this->csv($this->row()));

        self::assertSame(1, $code);
        self::assertStringContainsString('create-schema', $err);
    }

    /** @return array{int, string, string} */
    private function sync(string ...$args): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../bin/sync', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
