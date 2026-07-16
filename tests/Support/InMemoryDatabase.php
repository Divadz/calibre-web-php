<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Database\Migrator;
use PDO;

final class InMemoryDatabase
{
    public static function migrated(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');

        (new Migrator($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        return $pdo;
    }
}
