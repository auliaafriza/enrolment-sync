<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\ImportError;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\Options;
use EnrolmentSync\Import\RowResult;
use Closure;

/**
 * Minimal MCP server over stdio (newline-delimited JSON-RPC 2.0) with two tools.
 * Tokens live in this process, so they cannot be forged and end with the session.
 */
final class Server
{
    private const ROWS_SHOWN = 50;

    /** @var array<string, array{hash: string, suspendMissing: bool, fingerprint: string}> */
    private array $tokens = [];

    /** @param Closure(): Importer $importer */
    public function __construct(private readonly Closure $importer)
    {
    }

    /**
     * @param resource $in
     * @param resource $out
     */
    public function serve($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $message = json_decode($line, true);
            $reply = is_array($message)
                ? $this->handle($message)
                : $this->error(null, -32700, 'Parse error');
            if ($reply !== null) {
                fwrite($out, json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                fflush($out);
            }
        }
    }

    /**
     * @param array<mixed> $message
     * @return ?array<string, mixed> null for notifications
     */
    public function handle(array $message): ?array
    {
        if (!array_key_exists('id', $message)) {
            return null;
        }
        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($message['method'] ?? null) {
            'initialize' => $this->result($id, [
                'protocolVersion' => is_string($params['protocolVersion'] ?? null)
                    ? $params['protocolVersion']
                    : '2025-06-18',
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
            ]),
            'ping' => $this->result($id, new \stdClass()),
            'tools/list' => $this->result($id, ['tools' => $this->tools()]),
            'tools/call' => $this->call($id, $params),
            default => $this->error($id, -32601, 'Method not found'),
        };
    }

    /** @return list<array<string, mixed>> */
    private function tools(): array
    {
        $path = ['type' => 'string', 'description' => 'Path of the CSV file on this machine'];

        return [
            [
                'name' => 'preview_import',
                'description' => 'Show what importing a CSV file would change. Writes nothing. '
                    . 'Returns a token needed by apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => $path,
                        'suspend_missing' => [
                            'type' => 'boolean',
                            'description' => 'Suspend enrolments absent from the file. Default true.',
                        ],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previewed file. Needs the token preview_import returned for it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['path' => $path, 'token' => ['type' => 'string']],
                    'required' => ['path', 'token'],
                ],
            ],
        ];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function call(mixed $id, array $params): array
    {
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $path = $arguments['path'] ?? null;
        $name = $params['name'] ?? null;
        if ($name !== 'preview_import' && $name !== 'apply_import') {
            return $this->error($id, -32602, 'Unknown tool');
        }
        if (!is_string($path) || $path === '') {
            return $this->toolResult($id, 'The "path" argument is required.', true);
        }

        try {
            return $name === 'preview_import'
                ? $this->preview($id, $path, ($arguments['suspend_missing'] ?? true) !== false)
                : $this->apply($id, $path, is_string($arguments['token'] ?? null) ? $arguments['token'] : '');
        } catch (ImportError $e) {
            return $this->toolResult($id, $e->getMessage(), true);
        }
    }

    /** @return array<string, mixed> */
    private function preview(mixed $id, string $path, bool $suspendMissing): array
    {
        $copy = $this->copy($path);
        try {
            $rows = [];
            $omitted = 0;
            $suspensions = [];
            $summary = ($this->importer)()->run(
                $copy,
                new Options(apply: false, suspendMissing: $suspendMissing),
                static function (RowResult $row) use (&$rows, &$omitted): void {
                    // Creates and unchanged rows are covered by the counts.
                    if ($row->action === 'create' || $row->action === 'unchanged') {
                        return;
                    }
                    if (count($rows) < self::ROWS_SHOWN) {
                        $shown = $row->toArray();
                        unset($shown['raw']);
                        $rows[] = $shown + ['email' => $row->raw['email'], 'course_code' => $row->raw['course_code']];
                    } else {
                        $omitted++;
                    }
                },
                static function (array $enrolment) use (&$suspensions): void {
                    if (count($suspensions) < self::ROWS_SHOWN) {
                        $suspensions[] = $enrolment;
                    }
                },
            );

            $token = bin2hex(random_bytes(16));
            $this->tokens[$token] = [
                'hash' => (string) hash_file('sha256', $copy),
                'suspendMissing' => $suspendMissing,
                'fingerprint' => $summary->fingerprint,
            ];

            return $this->toolResult($id, (string) json_encode([
                'token' => $token,
                'summary' => $summary->toArray(),
                'rows_needing_attention' => $rows,
                'rows_not_shown' => $omitted,
                'suspensions' => $suspensions,
            ], JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
        } finally {
            unlink($copy);
        }
    }

    /** @return array<string, mixed> */
    private function apply(mixed $id, string $path, string $token): array
    {
        $issued = $this->tokens[$token] ?? null;
        if ($issued === null) {
            return $this->toolResult($id, 'Refused: run preview_import on this file first and pass its token.', true);
        }
        // Hash and import the same private copy, so the file cannot change in between.
        $copy = $this->copy($path);
        try {
            if (hash_file('sha256', $copy) !== $issued['hash']) {
                return $this->toolResult(
                    $id,
                    'Refused: this is not the file that was previewed. Run preview_import again.',
                    true,
                );
            }
            $summary = ($this->importer)()->run($copy, new Options(
                apply: true,
                suspendMissing: $issued['suspendMissing'],
                expectedFingerprint: $issued['fingerprint'],
            ));
            unset($this->tokens[$token]);

            return $this->toolResult($id, (string) json_encode(['summary' => $summary->toArray()], JSON_PRETTY_PRINT));
        } finally {
            unlink($copy);
        }
    }

    private function copy(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportError(ImportError::FILE, "Cannot read file: {$path}");
        }
        $copy = (string) tempnam(sys_get_temp_dir(), 'mcp');
        if (!copy($path, $copy)) {
            unlink($copy);
            throw new ImportError(ImportError::FILE, "Cannot read file: {$path}");
        }

        return $copy;
    }

    /** @return array<string, mixed> */
    private function toolResult(mixed $id, string $text, bool $isError = false): array
    {
        return $this->result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
