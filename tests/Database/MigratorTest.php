<?php

declare(strict_types=1);

namespace App\Tests\Database;

use App\Database\Migrator;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MigratorTest extends TestCase
{
    private string $migrationsDirectory;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->migrationsDirectory = sys_get_temp_dir() . '/calibre-web-php-migrations-test-' . uniqid();
        mkdir($this->migrationsDirectory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->migrationsDirectory . '/*.sql') ?: []);
        @rmdir($this->migrationsDirectory);
    }

    private function writeMigration(string $filename, string $sql): void
    {
        file_put_contents($this->migrationsDirectory . '/' . $filename, $sql);
    }

    #[Test]
    public function itAppliesPendingMigrationsInOrder(): void
    {
        $this->writeMigration('0002_second.sql', 'CREATE TABLE second (id INTEGER PRIMARY KEY);');
        $this->writeMigration('0001_first.sql', 'CREATE TABLE first (id INTEGER PRIMARY KEY);');

        $migrator = new Migrator($this->pdo, $this->migrationsDirectory);
        $applied = $migrator->migrate();

        self::assertSame(['0001_first.sql', '0002_second.sql'], $applied);

        $tables = $this->pdo
            ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('first', 'second')")
            ->fetchAll(PDO::FETCH_COLUMN);
        self::assertEqualsCanonicalizing(['first', 'second'], $tables);
    }

    #[Test]
    public function itDoesNotReapplyAlreadyAppliedMigrations(): void
    {
        $this->writeMigration('0001_first.sql', 'CREATE TABLE first (id INTEGER PRIMARY KEY);');

        $migrator = new Migrator($this->pdo, $this->migrationsDirectory);
        self::assertSame(['0001_first.sql'], $migrator->migrate());
        self::assertSame([], $migrator->migrate());
    }

    #[Test]
    public function itRecordsAppliedVersionsWithATimestamp(): void
    {
        $this->writeMigration('0001_first.sql', 'CREATE TABLE first (id INTEGER PRIMARY KEY);');

        (new Migrator($this->pdo, $this->migrationsDirectory))->migrate();

        $row = $this->pdo
            ->query('SELECT version, applied_at FROM schema_migrations')
            ->fetch();

        self::assertSame('0001_first.sql', $row['version']);
        self::assertNotEmpty($row['applied_at']);
    }

    #[Test]
    public function aFailingMigrationRollsBackAndIsNotRecordedAsApplied(): void
    {
        $this->writeMigration('0001_broken.sql', 'THIS IS NOT VALID SQL;');

        $migrator = new Migrator($this->pdo, $this->migrationsDirectory);

        $this->expectException(RuntimeException::class);

        try {
            $migrator->migrate();
        } finally {
            $count = (int) $this->pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
            self::assertSame(0, $count);
        }
    }

    #[Test]
    public function itReturnsAnEmptyArrayWhenNoMigrationsDirectoryExists(): void
    {
        $migrator = new Migrator($this->pdo, $this->migrationsDirectory . '/does-not-exist');

        self::assertSame([], $migrator->migrate());
    }
}
