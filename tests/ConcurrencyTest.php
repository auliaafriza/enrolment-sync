<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Db\Schema;

final class ConcurrencyTest extends DatabaseTestCase
{
    public function testAnImportWaitsForTheOneInProgress(): void
    {
        $this->createSchema();
        $this->db->beginTransaction();
        $this->db->exec('SELECT pg_advisory_xact_lock(' . Schema::LOCK_KEY . ')');

        $process = $this->start($this->csv($this->row()));
        usleep(1_500_000);
        self::assertTrue(proc_get_status($process[0])['running'], 'the import must be waiting');

        $this->db->commit();
        $this->assertSucceeds($process);
        self::assertCount(1, $this->snapshot());
    }

    public function testSimultaneousImportsLeaveTheNewestData(): void
    {
        $this->createSchema();
        $files = [];
        for ($version = 1; $version <= 6; $version++) {
            $rows = [];
            for ($i = 0; $i < 500; $i++) {
                $rows[] = $this->row([
                    'email' => "u{$i}@example.com",
                    'first_name' => "Version{$version}",
                    'source_updated_at' => sprintf('2026-02-%02dT08:00:00', $version),
                ]);
            }
            $files[] = $this->csv(...$rows);
        }
        shuffle($files);

        $processes = array_map($this->start(...), $files);
        array_map($this->assertSucceeds(...), $processes);

        $stored = $this->snapshot();
        self::assertCount(500, $stored);
        self::assertSame(['Version6'], array_values(array_unique(array_column($stored, 'first_name'))));
    }

    /** @return array{resource, array<int, resource>} */
    private function start(string $file): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../bin/sync', 'import', '--file', $file],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /** @param array{resource, array<int, resource>} $started */
    private function assertSucceeds(array $started): void
    {
        [$process, $pipes] = $started;
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $errors);
    }
}
