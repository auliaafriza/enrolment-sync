<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

final class MemoryTest extends DatabaseTestCase
{
    public function testImportsTwoHundredThousandRowsWithin128Megabytes(): void
    {
        $this->createSchema();
        $path = $this->file(self::HEADER . "\n");
        $handle = fopen($path, 'ab');
        for ($i = 1; $i <= 200_000; $i++) {
            fwrite($handle, $this->row(['email' => "student{$i}@example.com"]) . "\n");
        }
        fclose($handle);

        foreach (['dry run' => ['--dry-run'], 'apply' => [], 'apply again' => []] as $label => $extra) {
            $started = microtime(true);
            $process = proc_open(
                [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/../bin/sync', 'import',
                    '--file', $path, '--format=json', ...$extra],
                [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            $errors = (string) stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $errors);
            fwrite(STDERR, sprintf(" [200k %s: %.1fs] ", $label, microtime(true) - $started));
        }

        self::assertSame(200_000, (int) $this->db->query('SELECT count(*) FROM enrolments')->fetchColumn());
    }
}
