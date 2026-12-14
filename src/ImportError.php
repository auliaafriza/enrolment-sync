<?php

declare(strict_types=1);

namespace EnrolmentSync;

use RuntimeException;

/** An error that stops the whole import. The message is safe to show to a user. */
class ImportError extends RuntimeException
{
    public const FILE = 'file';
    public const DATABASE = 'database';
    public const BUSY = 'busy';
    public const STALE_PREVIEW = 'stale_preview';
    public const CONFIG = 'config';

    public function __construct(public readonly string $kind, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
