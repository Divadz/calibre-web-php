<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * Migrations versionnées explicites pour app.db (cahier des charges §4.2) : préféré à un
 * mécanisme d'auto-ALTER TABLE à la Python, plus sûr en environnement mutualisé.
 */
final class Migrator
{
    public function __construct(
        private readonly PDO $connection,
        private readonly string $migrationsDirectory,
    ) {
    }

    /** @return list<string> Les noms de fichiers de migration effectivement appliqués. */
    public function migrate(): array
    {
        $this->ensureMigrationsTableExists();

        $applied = $this->appliedVersions();
        $pending = $this->pendingMigrationFiles($applied);
        $newlyApplied = [];

        foreach ($pending as $file) {
            $this->applyMigration($file);
            $newlyApplied[] = basename($file);
        }

        return $newlyApplied;
    }

    private function ensureMigrationsTableExists(): void
    {
        $this->connection->exec(
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS schema_migrations (
                version    TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL
            )
            SQL,
        );
    }

    /** @return array<string, true> */
    private function appliedVersions(): array
    {
        $statement = $this->connection->query('SELECT version FROM schema_migrations');
        $versions = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);

        return array_fill_keys($versions, true);
    }

    /**
     * @param array<string, true> $applied
     * @return list<string>
     */
    private function pendingMigrationFiles(array $applied): array
    {
        if (!is_dir($this->migrationsDirectory)) {
            return [];
        }

        $files = glob($this->migrationsDirectory . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);

        return array_values(array_filter(
            $files,
            static fn (string $file): bool => !isset($applied[basename($file)]),
        ));
    }

    private function applyMigration(string $file): void
    {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Impossible de lire le fichier de migration : {$file}");
        }

        $this->connection->beginTransaction();

        try {
            $this->connection->exec($sql);

            $statement = $this->connection->prepare(
                'INSERT INTO schema_migrations (version, applied_at) VALUES (:version, :applied_at)',
            );
            $statement->execute([
                'version' => basename($file),
                'applied_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
            ]);

            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();

            throw new RuntimeException("Échec de la migration {$file} : {$exception->getMessage()}", previous: $exception);
        }
    }
}
