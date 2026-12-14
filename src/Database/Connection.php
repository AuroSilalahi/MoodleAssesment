<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Config;
use PDO;

final class Connection
{
    public static function create(Config $config): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $config->host, $config->port, $config->name);

        $pdo = new PDO($dsn, $config->user, $config->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        // Every timestamp we read or write is UTC.
        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
