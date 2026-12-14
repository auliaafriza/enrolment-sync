<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Db\Database;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Mcp\Server;

final class ApiAndMcpTest extends DatabaseTestCase
{
    public function testUploadPreviewFilterRejectsAndApply(): void
    {
        $this->createSchema();
        $root = sys_get_temp_dir() . '/sync-previews-' . bin2hex(random_bytes(4));
        $store = new PreviewStore($root);
        $api = new Api(static fn (): Importer => new Importer(Database::connect()), $store, copy(...));
        $file = $this->csv($this->row(), $this->row(['email' => '=bad']));

        $response = $api->handle('POST', '/api/imports', [], [], [
            'file' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => $file, 'name' => 'a.csv'],
        ]);
        self::assertSame(201, $response->status);
        $id = json_decode($response->body, true)['id'];
        self::assertSame([], $this->snapshot(), 'preview writes nothing');

        $rows = json_decode($api->handle('GET', "/api/imports/{$id}/rows", ['action' => 'skip'], [], [])->body, true);
        self::assertSame([1, 2], [$rows['total'], $rows['rows'][0]['line']]);

        $rejects = file_get_contents($api->handle('GET', "/api/imports/{$id}/rejects.csv", [], [], [])->file);
        self::assertStringContainsString("'=bad,", $rejects, 'formula is neutralised');
        self::assertStringContainsString('invalid_email', $rejects);
        self::assertStringNotContainsString('ana@example.com', $rejects);

        self::assertSame(200, $api->handle('POST', "/api/imports/{$id}/apply", [], [], [])->status);
        self::assertCount(1, $this->snapshot());
        self::assertSame(409, $api->handle('POST', "/api/imports/{$id}/apply", [], [], [])->status);
        self::assertSame(404, $api->handle('GET', '/api/imports/../../etc/rows', [], [], [])->status);

        $store->remove((string) $store->find($id));
        rmdir($root);
    }

    public function testChangesAreSentAsOldNewPairs(): void
    {
        $this->createSchema();
        $this->import($this->csv($this->row()));
        $root = sys_get_temp_dir() . '/sync-previews-' . bin2hex(random_bytes(4));
        $store = new PreviewStore($root);
        $api = new Api(static fn (): Importer => new Importer(Database::connect()), $store, copy(...));
        $file = $this->csv($this->row(['status' => 'suspended']), $this->row(['email' => 'new@example.com']));

        $id = json_decode($api->handle('POST', '/api/imports', [], [], [
            'file' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => $file, 'name' => 'a.csv'],
        ])->body)->id;
        $rows = json_decode($api->handle('GET', "/api/imports/{$id}/rows", [], [], [])->body)->rows;

        self::assertSame(['active', 'suspended'], $rows[0]->changes->status);
        self::assertEquals(new \stdClass(), $rows[1]->changes);

        $store->remove((string) $store->find($id));
        rmdir($root);
    }

    public function testMcpApplyNeedsATokenForTheSameFile(): void
    {
        $this->createSchema();
        $server = new Server(static fn (): Importer => new Importer(Database::connect()));
        $call = static fn (string $tool, array $arguments): array => $server->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])['result'];
        $file = $this->csv($this->row());
        $other = $this->csv($this->row(['email' => 'other@example.com']));

        self::assertTrue($call('apply_import', ['path' => $file, 'token' => 'guess'])['isError']);
        $token = json_decode($call('preview_import', ['path' => $file])['content'][0]['text'], true)['token'];
        self::assertTrue($call('apply_import', ['path' => $other, 'token' => $token])['isError']);
        self::assertSame([], $this->snapshot());

        self::assertFalse($call('apply_import', ['path' => $file, 'token' => $token])['isError']);
        self::assertCount(1, $this->snapshot());
        self::assertTrue($call('apply_import', ['path' => $file, 'token' => $token])['isError'], 'single use');
    }
}
