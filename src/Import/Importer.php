<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\ImportError;
use PDO;
use PDOException;
use Pdo\Pgsql;

/**
 * The import core shared by the CLI, the HTTP API and the MCP server.
 *
 * Rows are streamed into a temporary staging table and classified by the database, so
 * PHP memory use does not grow with the size of the file.
 */
final class Importer
{
    private const BATCH = 2000;

    public function __construct(
        private readonly Pgsql $db,
        private readonly CsvReader $reader = new CsvReader(),
        private readonly RowValidator $validator = new RowValidator(),
        private readonly int $lockTimeoutSeconds = 120,
    ) {
    }

    /**
     * @param ?callable(RowResult): void                                              $onRow
     * @param ?callable(array{email: string, course_code: string, role: string}): void $onSuspension
     */
    public function run(string $path, Options $options, ?callable $onRow = null, ?callable $onSuspension = null): Summary
    {
        try {
            // A preview reads one consistent snapshot. An apply must see what the
            // previous lock holder committed, which needs READ COMMITTED.
            $this->db->exec($options->apply
                ? 'BEGIN ISOLATION LEVEL READ COMMITTED'
                : 'BEGIN ISOLATION LEVEL REPEATABLE READ');
            $this->requireSchema($options->apply);
            $this->stage($path);
            if ($options->apply) {
                $this->lock();
            }
            $this->plan($options->suspendMissing);
            $summary = $this->summarise($options);

            if ($options->apply) {
                if ($options->expectedFingerprint !== null && $options->expectedFingerprint !== $summary->fingerprint) {
                    throw new ImportError(
                        ImportError::STALE_PREVIEW,
                        'The data changed since the preview, so nothing was applied. Preview the file again.',
                    );
                }
                $this->write();
                $this->db->exec('COMMIT');
            }

            $this->emit($onRow, $onSuspension);

            if ($options->apply) {
                $this->db->exec('DROP TABLE staging, plan, person, removals');
            } else {
                $this->db->exec('ROLLBACK');
            }

            return $summary;
        } catch (PDOException $e) {
            $this->rollback();
            throw new ImportError(ImportError::DATABASE, 'Database error: ' . $e->getMessage(), $e);
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    private function rollback(): void
    {
        try {
            $this->db->exec('ROLLBACK');
        } catch (PDOException) {
            // The connection is gone; the server has already discarded the transaction.
        }
    }

    private function requireSchema(bool $apply): void
    {
        if ($this->db->query("SELECT to_regclass('enrolments') IS NOT NULL")->fetchColumn()) {
            return;
        }
        if ($apply) {
            throw new ImportError(ImportError::DATABASE, 'The schema does not exist. Run: php bin/sync create-schema');
        }
        // A preview against a brand new database behaves as if the tables were empty.
        $this->db->exec(<<<'SQL'
            CREATE TEMP TABLE users (id bigint, email text, first_name text, last_name text,
                name_source_updated_at timestamptz) ON COMMIT DROP;
            CREATE TEMP TABLE enrolments (id bigint, user_id bigint, course_code text, role text,
                starts_at timestamptz, ends_at timestamptz, status text, source_updated_at timestamptz) ON COMMIT DROP;
            SQL);
    }

    private function stage(string $path): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TEMP TABLE staging (
                line int NOT NULL, reason text, detail text NOT NULL, email text, first_name text,
                last_name text, course_code text, role text, starts_at timestamptz, ends_at timestamptz,
                status text, source_updated_at timestamptz, raw jsonb NOT NULL
            )
            SQL);

        $batch = [];
        foreach ($this->reader->read($path) as $line => $record) {
            $row = $this->validator->validate($record);
            $raw = array_map(
                static fn (string $value): string => str_replace(
                    "\0",
                    '',
                    mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252'),
                ),
                $record->values,
            );
            $batch[] = implode("\t", array_map($this->copyValue(...), [
                $line, $row->reason?->value, $row->detail, $row->email, $row->firstName, $row->lastName,
                $row->courseCode, $row->role, $this->timestamp($row->startsAt), $this->timestamp($row->endsAt),
                $row->status, $this->timestamp($row->sourceUpdatedAt),
                json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]));
            if (count($batch) === self::BATCH) {
                $this->db->copyFromArray('staging', $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->db->copyFromArray('staging', $batch);
        }
        $this->db->exec('CREATE INDEX ON staging (email, course_code); ANALYZE staging');
    }

    private function copyValue(int|string|null $value): string
    {
        return $value === null
            ? '\\N'
            : strtr((string) $value, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r', "\0" => '']);
    }

    private function timestamp(?int $unix): ?string
    {
        return $unix === null ? null : gmdate('Y-m-d H:i:s', $unix) . '+00';
    }

    private function lock(): void
    {
        $this->db->exec(sprintf("SET LOCAL lock_timeout = '%ds'", $this->lockTimeoutSeconds));
        try {
            $this->db->exec('SELECT pg_advisory_xact_lock(' . Schema::LOCK_KEY . ')');
        } catch (PDOException $e) {
            if ($e->getCode() === '55P03') {
                throw new ImportError(ImportError::BUSY, 'Another import is still running. Try again later.', $e);
            }
            throw $e;
        }
    }

    private function plan(bool $suspendMissing): void
    {
        $this->db->exec(file_get_contents(__DIR__ . '/plan.sql'));
        $this->db->exec('CREATE TEMP TABLE removals (id bigint, email text, course_code text, role text)');
        if ($suspendMissing) {
            $this->db->exec(file_get_contents(__DIR__ . '/removals.sql'));
        }
    }

    private function summarise(Options $options): Summary
    {
        $actions = array_fill_keys(['create', 'update', 'unchanged', 'skip', 'conflict'], 0);
        $reasons = [];
        $rows = 0;
        foreach ($this->db->query('SELECT action, reason, count(*) AS n FROM plan GROUP BY 1, 2') as $group) {
            $actions[$group['action']] += (int) $group['n'];
            $reasons[$group['reason']] = ($reasons[$group['reason']] ?? 0) + (int) $group['n'];
            $rows += (int) $group['n'];
        }
        $suspensions = (int) $this->db->query('SELECT count(*) FROM removals')->fetchColumn();

        $fingerprint = (string) $this->db->query(<<<'SQL'
            SELECT md5(
                coalesce((SELECT string_agg(md5(row(p.line, p.action, p.reason, p.changes)::text), '' ORDER BY p.line)
                    FROM plan p), '')
                || '/' || coalesce((SELECT string_agg(r.id::text, ',' ORDER BY r.id) FROM removals r), ''))
            SQL)->fetchColumn();

        $warnings = [];
        $unidentified = (int) $this->db->query('SELECT count(*) FROM staging WHERE email IS NULL')->fetchColumn();
        if ($rows === 0) {
            $warnings[] = 'The file has no data rows.';
        }
        if ($suspensions > 0 && $unidentified > 0) {
            $warnings[] = "{$unidentified} row(s) have no readable email, so their enrolments "
                . 'may be among those listed for suspension.';
        }

        return new Summary($options->apply, $rows, $actions, $reasons, $suspensions, $fingerprint, $warnings);
    }

    private function write(): void
    {
        $this->db->exec(file_get_contents(__DIR__ . '/apply.sql'));
    }

    /**
     * Reads results through server-side cursors: PDO would otherwise buffer every row.
     */
    private function emit(?callable $onRow, ?callable $onSuspension): void
    {
        if ($onRow !== null) {
            $this->each(
                'SELECT p.line, p.action, p.reason, p.detail, p.changes, s.raw
                 FROM plan p JOIN staging s USING (line) ORDER BY p.line',
                static function (array $row) use ($onRow): void {
                    $onRow(new RowResult(
                        (int) $row['line'],
                        $row['action'],
                        $row['reason'],
                        $row['detail'],
                        json_decode($row['changes'], true, flags: JSON_THROW_ON_ERROR),
                        json_decode($row['raw'], true, flags: JSON_THROW_ON_ERROR),
                    ));
                },
            );
        }
        if ($onSuspension !== null) {
            $this->each('SELECT email, course_code, role FROM removals ORDER BY email, course_code', $onSuspension);
        }
    }

    /** @param callable(array<string, mixed>): void $callback */
    private function each(string $sql, callable $callback): void
    {
        // WITH HOLD lets the same code run inside a preview and after an apply has committed.
        $this->db->exec("DECLARE results CURSOR WITH HOLD FOR {$sql}");
        do {
            $rows = $this->db->query('FETCH ' . self::BATCH . ' FROM results')->fetchAll();
            foreach ($rows as $row) {
                $callback($row);
            }
        } while ($rows !== []);
        $this->db->exec('CLOSE results');
    }
}
