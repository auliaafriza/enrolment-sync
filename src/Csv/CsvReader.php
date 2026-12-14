<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\ImportError;
use Generator;

/**
 * Streaming RFC 4180 reader.
 *
 * fgetcsv() is not used because an unterminated quote makes it swallow the rest of the
 * file into one field, which silently loses rows and can exhaust memory.
 */
final class CsvReader
{
    private const MAX_RECORD_BYTES = 65536;
    private const REQUIRED = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    /**
     * @return Generator<int, CsvRecord> keyed by 1-based data record number (header excluded).
     *                                   Blank lines consume a number but are not yielded.
     */
    public function read(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportError(ImportError::FILE, "Cannot read file: {$path}");
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportError(ImportError::FILE, "Cannot open file: {$path}");
        }

        try {
            $start = (string) fread($handle, self::MAX_RECORD_BYTES);
            if (str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF")) {
                throw new ImportError(ImportError::FILE, 'The file is UTF-16. Export it as UTF-8 CSV.');
            }
            $eol = !str_contains($start, "\n") && str_contains($start, "\r") ? "\r" : "\n";
            fseek($handle, str_starts_with($start, "\xEF\xBB\xBF") ? 3 : 0);

            $headerLine = $this->line($handle, $eol);
            if ($headerLine === null || trim($headerLine) === '') {
                throw new ImportError(ImportError::FILE, 'The file is empty or has no header row.');
            }
            $delimiter = $this->delimiter($headerLine);
            $header = $this->header($headerLine, $delimiter);

            $number = 0;
            while (($line = $this->line($handle, $eol)) !== null) {
                $number++;
                if (rtrim($line, "\r\n") === '') {
                    continue;
                }
                [$fields, $error, $continuations] = $this->record($handle, $line, $delimiter, $eol, $number);
                if ($error === null && count($fields) !== count($header)) {
                    $error = sprintf('expected %d columns, found %d', count($header), count($fields));
                }
                // A broken record spanning several lines means rows were merged. Carrying on
                // would lose them, and their enrolments would look absent from the file.
                $merged = $error !== null && $continuations !== [];
                foreach ($continuations as $continuation) {
                    // A continuation that is a whole row by itself was not meant to be text.
                    $merged = $merged || substr_count($continuation, $delimiter) === count($header) - 1;
                }
                if ($merged) {
                    throw new ImportError(
                        ImportError::FILE,
                        "Malformed CSV: mismatched quotes starting at data row {$number}.",
                    );
                }
                $values = [];
                foreach ($header as $i => $name) {
                    $values[$name] = $fields[$i] ?? '';
                }
                yield $number => new CsvRecord($values, $error);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private function line($handle, string $eol): ?string
    {
        $limit = self::MAX_RECORD_BYTES + 1;
        $line = $eol === "\n" ? fgets($handle, $limit + 1) : stream_get_line($handle, $limit, "\r");
        if ($line === false) {
            return null;
        }
        if (strlen($line) > self::MAX_RECORD_BYTES) {
            throw new ImportError(ImportError::FILE, 'Malformed CSV: a line is longer than 64 KiB.');
        }

        return $line;
    }

    private function delimiter(string $header): string
    {
        $unquoted = (string) preg_replace('/"[^"]*"/', '', $header);
        $counts = [];
        foreach ([',', ';', "\t"] as $candidate) {
            $counts[$candidate] = substr_count($unquoted, $candidate);
        }
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return list<string> */
    private function header(string $line, string $delimiter): array
    {
        $names = array_map(
            static fn (string $name): string => strtolower(trim($name)),
            str_getcsv(rtrim($line, "\r\n"), $delimiter, '"', ''),
        );
        $missing = array_diff(self::REQUIRED, $names);
        if ($missing !== []) {
            throw new ImportError(ImportError::FILE, 'Missing required column(s): ' . implode(', ', $missing));
        }
        foreach (array_count_values($names) as $name => $count) {
            if ($count > 1 && in_array($name, self::REQUIRED, true)) {
                throw new ImportError(ImportError::FILE, "Column appears more than once: {$name}");
            }
        }

        return $names;
    }

    /**
     * Splits one record, reading further lines while inside a quoted field.
     * A quote only opens a quoted field at the start of a field; elsewhere it is literal.
     *
     * @param resource $handle
     * @return array{list<string>, ?string, list<string>} fields, problem, extra lines consumed
     */
    private function record($handle, string $line, string $delimiter, string $eol, int $number): array
    {
        if (!str_contains($line, '"')) {
            return [explode($delimiter, rtrim($line, "\r\n")), null, []];
        }

        $fields = [];
        $field = '';
        $error = null;
        $quoted = false;
        $closed = false;
        $continuations = [];
        $bytes = strlen($line);
        $i = 0;
        while (true) {
            if ($i >= strlen($line)) {
                if (!$quoted) {
                    break;
                }
                $next = $this->line($handle, $eol);
                $bytes += strlen((string) $next);
                if ($next === null || $bytes > self::MAX_RECORD_BYTES) {
                    throw new ImportError(
                        ImportError::FILE,
                        "Malformed CSV: unterminated quoted field starting at data row {$number}.",
                    );
                }
                if ($eol === "\r") {
                    $field .= "\r";
                }
                $line = $next;
                $continuations[] = $next;
                $i = 0;
                continue;
            }
            $char = $line[$i++];
            if ($quoted) {
                if ($char !== '"') {
                    $field .= $char;
                } elseif (($line[$i] ?? '') === '"') {
                    $field .= '"';
                    $i++;
                } else {
                    $quoted = false;
                    $closed = true;
                }
            } elseif ($char === $delimiter) {
                $fields[] = $field;
                $field = '';
                $closed = false;
            } elseif ($char === "\r" || $char === "\n") {
                continue;
            } elseif ($char === '"' && $field === '' && !$closed) {
                $quoted = true;
            } else {
                if ($closed) {
                    $error = 'malformed CSV: text after a closing quote';
                }
                $field .= $char;
            }
        }
        $fields[] = $field;

        return [$fields, $error, $continuations];
    }
}
