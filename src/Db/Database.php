<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use EnrolmentSync\ImportError;
use PDO;
use PDOException;
use Pdo\Pgsql;

final class Database
{
    /** Settings come only from the environment; nothing is hard-coded. */
    public static function connect(): Pgsql
    {
        $env = [];
        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $name) {
            $value = getenv($name);
            if ($value === false || $value === '') {
                throw new ImportError(ImportError::CONFIG, "Environment variable {$name} is not set.");
            }
            $env[$name] = $value;
        }
        $dsn = sprintf(
            "pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5",
            $env['DB_HOST'],
            (int) (getenv('DB_PORT') ?: 5432),
            $env['DB_NAME'],
        );

        try {
            return new Pgsql($dsn, $env['DB_USER'], $env['DB_PASSWORD'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
            throw new ImportError(ImportError::DATABASE, 'Cannot connect to the database: ' . $e->getMessage(), $e);
        }
    }
}
