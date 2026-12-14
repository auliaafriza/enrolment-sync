<?php

declare(strict_types=1);

use EnrolmentSync\Db\Database;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Import\Importer;

require __DIR__ . '/../src/autoload.php';

// PHP warnings must never be mixed into a JSON response.
ini_set('display_errors', '0');

try {
    $api = new Api(
        static fn (): Importer => new Importer(Database::connect()),
        new PreviewStore(getenv('SYNC_STORAGE_DIR') ?: __DIR__ . '/../var/previews'),
        move_uploaded_file(...),
    );
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    // PHP discards the whole body, silently, when it exceeds post_max_size.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/api/imports' && $_FILES === []
        && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_parse_quantity((string) ini_get('post_max_size'))
    ) {
        Response::error(413, 'too_large', 'The file is larger than the server accepts.')->send();

        return;
    }
    $api->handle($_SERVER['REQUEST_METHOD'], $path, $_GET, $_POST, $_FILES)->send();
} catch (Throwable $e) {
    error_log((string) $e);
    Response::error(500, 'internal', 'Unexpected server error. See the server log.')->send();
}
