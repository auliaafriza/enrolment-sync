<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Db\Schema;
use EnrolmentSync\ImportError;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\Options;
use EnrolmentSync\Import\RowResult;

final class Application
{
    private const OK = 0;
    private const IMPORT_FAILED = 1;
    private const USAGE = 2;

    private const HELP = <<<'TXT'
        Usage:
          php bin/sync create-schema
          php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--keep-missing]

          --keep-missing   do not suspend enrolments that are absent from the file

        Exit codes: 0 done (rows may still have been rejected), 1 import failed, 2 bad arguments.

        TXT;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(private $out, private $err)
    {
    }

    /** @param list<string> $args arguments after the script name */
    public function run(array $args): int
    {
        $command = array_shift($args);
        try {
            if ($command === '--help' || $command === 'help') {
                fwrite($this->out, self::HELP);

                return self::OK;
            }
            if ($command === 'create-schema' && $args === []) {
                Schema::create(Database::connect());
                fwrite($this->out, "Schema is ready.\n");

                return self::OK;
            }
            if ($command === 'import') {
                return $this->import($args);
            }

            return $this->usage($command === null ? 'No command given.' : 'Unknown command or arguments.');
        } catch (ImportError $e) {
            fwrite($this->err, 'Error: ' . $e->getMessage() . "\n");

            return self::IMPORT_FAILED;
        } catch (\PDOException $e) {
            fwrite($this->err, 'Error: database error: ' . $e->getMessage() . "\n");

            return self::IMPORT_FAILED;
        }
    }

    private function usage(string $problem): int
    {
        fwrite($this->err, "Error: {$problem}\n\n" . self::HELP);

        return self::USAGE;
    }

    /** @param list<string> $args */
    private function import(array $args): int
    {
        $file = null;
        $format = 'text';
        $dryRun = false;
        $keepMissing = false;

        for ($i = 0; $i < count($args); $i++) {
            [$name, $value] = array_pad(explode('=', $args[$i], 2), 2, null);
            if ($name === '--file' || $name === '--format') {
                $value ??= $args[++$i] ?? null;
                if ($value === null || $value === '') {
                    return $this->usage("{$name} needs a value.");
                }
                if ($name === '--file') {
                    $file = $value;
                } else {
                    $format = $value;
                }
            } elseif ($name === '--dry-run' && $value === null) {
                $dryRun = true;
            } elseif ($name === '--keep-missing' && $value === null) {
                $keepMissing = true;
            } else {
                return $this->usage("Unknown argument: {$args[$i]}");
            }
        }
        if ($file === null) {
            return $this->usage('--file is required.');
        }
        if ($format !== 'json' && $format !== 'text') {
            return $this->usage('--format must be json or text.');
        }

        $importer = new Importer(Database::connect());
        $options = new Options(apply: !$dryRun, suspendMissing: !$keepMissing);
        if ($format === 'json') {
            $this->json($importer, $file, $options);
        } else {
            $this->text($importer, $file, $options);
        }

        return self::OK;
    }

    /** Prints exactly the shape the brief requires, one row at a time. */
    private function json(Importer $importer, string $file, Options $options): void
    {
        $separator = '{"rows":[';
        $summary = $importer->run($file, $options, function (RowResult $row) use (&$separator): void {
            fwrite($this->out, $separator . json_encode(
                ['line' => $row->line, 'action' => $row->action, 'reason' => $row->reason],
                JSON_THROW_ON_ERROR,
            ));
            $separator = ',';
        });
        fwrite($this->out, ($separator === ',' ? '' : $separator) . "]}\n");
        // Kept off stdout so the JSON stays exact.
        if ($summary->suspensions > 0) {
            $verb = $options->apply ? 'Suspended' : 'Would suspend';
            fwrite($this->err, "{$verb} {$summary->suspensions} enrolment(s) absent from the file.\n");
        }
        foreach ($summary->warnings as $warning) {
            fwrite($this->err, "Warning: {$warning}\n");
        }
    }

    private function text(Importer $importer, string $file, Options $options): void
    {
        $summary = $importer->run(
            $file,
            $options,
            function (RowResult $row): void {
                if ($row->action === 'unchanged' && $row->detail === '') {
                    return;
                }
                $parts = [$row->detail];
                foreach ($row->changes as $field => [$old, $new]) {
                    $parts[] = "{$field}: {$old} -> {$new}";
                }
                fwrite($this->out, rtrim(sprintf(
                    'row %d  %-9s %-22s %s %s  %s',
                    $row->line,
                    $row->action,
                    $row->reason,
                    $this->printable($row->raw['email'] ?? ''),
                    $this->printable($row->raw['course_code'] ?? ''),
                    $this->printable(implode('; ', array_filter($parts))),
                )) . "\n");
            },
            function (array $enrolment): void {
                fwrite($this->out, "suspend  not in file: {$enrolment['email']} {$enrolment['course_code']}\n");
            },
        );

        $counts = [];
        foreach ($summary->actions as $action => $count) {
            $counts[] = "{$action}: {$count}";
        }
        fwrite($this->out, sprintf(
            "\n%s %d row(s). %s, suspend: %d\n",
            $options->apply ? 'Applied' : 'Dry run of',
            $summary->rows,
            implode(', ', $counts),
            $summary->suspensions,
        ));
        foreach ($summary->warnings as $warning) {
            fwrite($this->out, "Warning: {$warning}\n");
        }
    }

    /** Stops file content from sending escape sequences to the terminal. */
    private function printable(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($value, 'UTF-8'));
    }
}
