<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\Options;
use EnrolmentSync\Import\RowResult;
use EnrolmentSync\Import\Summary;
use PHPUnit\Framework\TestCase;
use Pdo\Pgsql;

/**
 * Tests run against a real PostgreSQL, inside their own schema so that application
 * data in the same database is never touched.
 */
abstract class DatabaseTestCase extends TestCase
{
    private const SCHEMA = 'enrolment_sync_test';
    protected const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    protected Pgsql $db;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        // libpq reads PGOPTIONS, so child processes started by tests use the schema too.
        putenv('PGOPTIONS=-c search_path=' . self::SCHEMA . ' -c client_min_messages=warning');
        $this->db = Database::connect();
        $this->db->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE; CREATE SCHEMA ' . self::SCHEMA);
    }

    protected function tearDown(): void
    {
        // A failed assertion can leave a transaction open, holding locks that would
        // hang every later test.
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        $this->db->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
        array_map('unlink', $this->files);
        putenv('PGOPTIONS');
    }

    protected function createSchema(): void
    {
        Schema::create($this->db);
    }

    protected function csv(string ...$rows): string
    {
        return $this->file(self::HEADER . "\n" . implode("\n", $rows) . "\n");
    }

    protected function file(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sync');
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }

    /** A valid row with any column replaced. */
    protected function row(array $columns = []): string
    {
        $row = array_merge([
            'email' => 'ana@example.com',
            'first_name' => 'Ana',
            'last_name' => 'Lee',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-01T09:00:00',
            'ends_at' => '2026-11-01T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-01T08:00:00',
        ], $columns);

        return implode(',', array_values($row));
    }

    /** @return array{Summary, array<int, RowResult>} */
    protected function import(string $path, ?Options $options = null): array
    {
        $rows = [];
        $summary = (new Importer(Database::connect()))->run(
            $path,
            $options ?? new Options(apply: true),
            static function (RowResult $row) use (&$rows): void {
                $rows[$row->line] = $row;
            },
        );

        return [$summary, $rows];
    }

    /**
     * @param array<int, RowResult> $rows
     * @return array<int, string> line => "action reason"
     */
    protected function verdicts(array $rows): array
    {
        return array_map(static fn (RowResult $r): string => "{$r->action} {$r->reason}", $rows);
    }

    /** @return list<array<string, mixed>> everything stored, including ids */
    protected function snapshot(): array
    {
        return $this->db->query(
            'SELECT u.id AS user_id, u.email, u.first_name, u.last_name, u.name_source_updated_at,
                    e.id, e.course_code, e.role, e.starts_at, e.ends_at, e.status, e.source_updated_at,
                    e.xmin::text AS version, u.xmin::text AS user_version
             FROM enrolments e JOIN users u ON u.id = e.user_id ORDER BY u.email, e.course_code',
        )->fetchAll();
    }
}
