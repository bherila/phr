<?php

namespace Tests\Support\Database;

/**
 * A logged statement with its identifiers in double quotes, whichever driver wrote it.
 * SQLite and PostgreSQL quote identifiers that way and MariaDB in backticks, so a test
 * that matches the SQL it sees compares this instead of the raw statement.
 */
final class QuotedSql
{
    public static function of(string $sql): string
    {
        return str_replace('`', '"', $sql);
    }
}
