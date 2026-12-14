<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\ImportError;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\Options;
use EnrolmentSync\Import\RowResult;
use EnrolmentSync\Report\RejectsCsv;
use Closure;

final class Api
{
    private const PAGE_SIZE = 100;
    private const SUSPENSIONS_SHOWN = 200;

    /**
     * @param Closure(): Importer       $importer  connects only when a request needs the database
     * @param Closure(string, string): bool $moveUpload
     */
    public function __construct(
        private readonly Closure $importer,
        private readonly PreviewStore $store,
        private readonly Closure $moveUpload,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    public function handle(string $method, string $path, array $query, array $post, array $files): Response
    {
        try {
            if ($method === 'GET' && $path === '/api/health') {
                return Response::json(['ok' => true]);
            }
            if ($method === 'POST' && $path === '/api/imports') {
                return $this->preview($post, $files);
            }
            if (preg_match('#^/api/imports/([^/]+)/(rows|apply|rejects\.csv)$#', $path, $m) === 1) {
                $dir = $this->store->find($m[1]);
                if ($dir === null) {
                    return Response::error(404, 'not_found', 'This preview does not exist or has expired.');
                }

                return match ([$method, $m[2]]) {
                    ['GET', 'rows'] => $this->rows($dir, $query),
                    ['POST', 'apply'] => $this->apply($dir),
                    ['GET', 'rejects.csv'] => new Response(200, [
                        'Content-Type' => 'text/csv; charset=utf-8',
                        'Content-Disposition' => 'attachment; filename="rejects.csv"',
                    ], file: "{$dir}/rejects.csv"),
                    default => Response::error(405, 'method_not_allowed', 'Method not allowed.'),
                };
            }

            return Response::error(404, 'not_found', 'No such endpoint.');
        } catch (ImportError $e) {
            $status = match ($e->kind) {
                ImportError::FILE => 422,
                ImportError::BUSY, ImportError::STALE_PREVIEW => 409,
                ImportError::DATABASE => 503,
                default => 500,
            };
            if ($status >= 500) {
                error_log($e->getMessage());

                // Driver messages can expose host names and data.
                return Response::error($status, $e->kind, 'The database or server is unavailable. See the server log.');
            }

            return Response::error($status, $e->kind, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    private function preview(array $post, array $files): Response
    {
        $upload = $files['file'] ?? null;
        if (!is_array($upload) || !is_int($upload['error'] ?? null)) {
            return Response::error(400, 'no_file', 'Send one CSV file in the "file" field.');
        }
        if (in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return Response::error(413, 'too_large', 'The file is larger than the server accepts.');
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            return Response::error(400, 'upload_failed', 'The upload did not complete. Try again.');
        }

        [$id, $dir] = $this->store->create();
        $keep = false;
        try {
            if (!($this->moveUpload)($upload['tmp_name'], "{$dir}/upload.csv")) {
                return Response::error(500, 'upload_failed', 'The uploaded file could not be stored.');
            }
            $suspendMissing = ($post['suspend_missing'] ?? '1') !== '0';

            $rows = fopen("{$dir}/rows.jsonl", 'wb');
            $rejectsFile = fopen("{$dir}/rejects.csv", 'wb');
            $rejects = new RejectsCsv($rejectsFile);
            $suspensions = [];
            $summary = ($this->importer)()->run(
                "{$dir}/upload.csv",
                new Options(apply: false, suspendMissing: $suspendMissing),
                static function (RowResult $row) use ($rows, $rejects): void {
                    fwrite($rows, json_encode(
                        $row->toArray(),
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                            | JSON_FORCE_OBJECT,
                    ) . "\n");
                    $rejects->add($row);
                },
                static function (array $enrolment) use (&$suspensions): void {
                    if (count($suspensions) < self::SUSPENSIONS_SHOWN) {
                        $suspensions[] = $enrolment;
                    }
                },
            );
            fclose($rows);
            fclose($rejectsFile);

            $meta = [
                'id' => $id,
                'filename' => basename((string) ($upload['name'] ?? 'upload.csv')),
                'suspendMissing' => $suspendMissing,
                'summary' => $summary->toArray(),
                'suspensions' => $suspensions,
            ];
            file_put_contents("{$dir}/meta.json", json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $keep = true;

            return Response::json($meta, 201);
        } finally {
            if (!$keep) {
                $this->store->remove($dir);
            }
        }
    }

    /** @param array<string, mixed> $query */
    private function rows(string $dir, array $query): Response
    {
        $action = is_string($query['action'] ?? null) ? $query['action'] : '';
        $reason = is_string($query['reason'] ?? null) ? $query['reason'] : '';
        $page = max(1, (int) (is_string($query['page'] ?? null) ? $query['page'] : 1));
        $first = ($page - 1) * self::PAGE_SIZE;

        $rows = [];
        $total = 0;
        $handle = fopen("{$dir}/rows.jsonl", 'rb');
        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, false, flags: JSON_THROW_ON_ERROR);
            if (($action !== '' && $row->action !== $action) || ($reason !== '' && $row->reason !== $reason)) {
                continue;
            }
            if ($total >= $first && $total < $first + self::PAGE_SIZE) {
                $rows[] = $row;
            }
            $total++;
        }
        fclose($handle);

        return Response::json(['rows' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => self::PAGE_SIZE]);
    }

    private function apply(string $dir): Response
    {
        $meta = json_decode((string) file_get_contents("{$dir}/meta.json"), true, flags: JSON_THROW_ON_ERROR);
        $summary = ($this->importer)()->run("{$dir}/upload.csv", new Options(
            apply: true,
            suspendMissing: $meta['suspendMissing'],
            expectedFingerprint: $meta['summary']['fingerprint'],
        ));

        return Response::json(['summary' => $summary->toArray()]);
    }
}
