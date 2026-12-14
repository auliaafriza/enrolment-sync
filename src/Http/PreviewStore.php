<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\ImportError;

/**
 * Keeps each uploaded file and its preview on disk, so that filtering and paging do not
 * re-run the import. Contains personal data, so old previews are removed.
 */
final class PreviewStore
{
    private const MAX_AGE_SECONDS = 86400;

    public function __construct(private readonly string $root)
    {
    }

    /** @return array{string, string} id and directory */
    public function create(): array
    {
        $this->prune();
        $id = bin2hex(random_bytes(16));
        $dir = "{$this->root}/{$id}";
        if (!mkdir($dir, 0700, true)) {
            throw new ImportError(ImportError::CONFIG, 'Cannot write to the preview storage directory.');
        }

        return [$id, $dir];
    }

    public function find(string $id): ?string
    {
        $dir = "{$this->root}/{$id}";

        return preg_match('/^[0-9a-f]{32}$/', $id) === 1 && is_file("{$dir}/meta.json") ? $dir : null;
    }

    public function remove(string $dir): void
    {
        array_map('unlink', glob("{$dir}/*") ?: []);
        rmdir($dir);
    }

    private function prune(): void
    {
        foreach (glob("{$this->root}/*", GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - self::MAX_AGE_SECONDS) {
                $this->remove($dir);
            }
        }
    }
}
