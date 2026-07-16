<?php

declare(strict_types=1);

namespace App\Tests\Database;

use App\Config\Config;
use App\Database\Connection;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/calibre-web-php-connection-test-' . uniqid();
        mkdir($this->projectRoot);

        file_put_contents(
            $this->projectRoot . '/.env',
            <<<ENV
            CALIBRE_LIBRARY_PATH=nested/metadata.db
            APP_DATABASE_PATH=nested/app.db
            ENV,
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectRoot);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }

    private function connection(): Connection
    {
        return new Connection(Config::fromEnvFile($this->projectRoot));
    }

    #[Test]
    public function itOpensTheCalibreAndAppDatabasesAsDistinctPdoInstances(): void
    {
        $connection = $this->connection();

        $calibre = $connection->calibre();
        $app = $connection->app();

        self::assertInstanceOf(PDO::class, $calibre);
        self::assertInstanceOf(PDO::class, $app);
        self::assertNotSame($calibre, $app);
    }

    #[Test]
    public function itReusesTheSameConnectionOnRepeatedCalls(): void
    {
        $connection = $this->connection();

        self::assertSame($connection->calibre(), $connection->calibre());
        self::assertSame($connection->app(), $connection->app());
    }

    #[Test]
    public function itCreatesTheParentDirectoryWhenMissing(): void
    {
        self::assertDirectoryDoesNotExist($this->projectRoot . '/nested');

        $this->connection()->app();

        self::assertDirectoryExists($this->projectRoot . '/nested');
        self::assertFileExists($this->projectRoot . '/nested/app.db');
    }

    #[Test]
    public function itSetsTheExpectedPragmas(): void
    {
        $pdo = $this->connection()->app();

        self::assertSame('1', (string) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
        self::assertSame('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()));
        self::assertSame('5000', (string) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
    }
}
