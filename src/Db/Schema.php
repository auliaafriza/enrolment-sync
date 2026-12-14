<?php

declare(strict_types=1);

namespace EnrolmentSync\Db;

use PDO;

final class Schema
{
    /** Shared by schema creation and imports so that only one writer runs at a time. */
    public const LOCK_KEY = 727_001;

    public static function create(PDO $db): void
    {
        $db->beginTransaction();
        $db->exec('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                email text NOT NULL UNIQUE,
                first_name text NOT NULL,
                last_name text NOT NULL,
                name_source_updated_at timestamptz NOT NULL
            );
            CREATE TABLE IF NOT EXISTS enrolments (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                user_id bigint NOT NULL REFERENCES users (id),
                course_code text NOT NULL,
                role text NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL CHECK (ends_at >= starts_at),
                status text NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at timestamptz NOT NULL,
                UNIQUE (user_id, course_code)
            );
            SQL);
        $db->commit();
    }
}
