<?php

declare(strict_types=1);

namespace App\Catalog;

use PDO;

/**
 * Lecture des colonnes personnalisées Calibre (cahier des charges §4.2/§7.1). Introspecte la table
 * `custom_columns` (schéma dynamique) et lit les valeurs des colonnes texte normalisées multi-valeurs
 * (« étagère »). Tolérant : une bibliothèque sans colonne perso (table absente) renvoie simplement des
 * listes vides.
 */
final class CustomColumnRepository
{
    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    /** @return list<CustomColumn> Toutes les colonnes déclarées (hors marquées pour suppression). */
    public function discover(): array
    {
        if (!$this->tableExists('custom_columns')) {
            return [];
        }

        $statement = $this->connection->query(
            'SELECT id, label, name, datatype, is_multiple, normalized FROM custom_columns WHERE mark_for_delete = 0 ORDER BY id',
        );
        if ($statement === false) {
            return [];
        }

        return array_map(
            static fn (array $row): CustomColumn => new CustomColumn(
                (int) $row['id'],
                (string) $row['label'],
                (string) $row['name'],
                (string) $row['datatype'],
                (bool) $row['is_multiple'],
                (bool) $row['normalized'],
            ),
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /** @return list<CustomColumn> Colonnes gérées (texte normalisé multi-valeurs, type « étagère »). */
    public function supportedColumns(): array
    {
        return array_values(array_filter($this->discover(), static fn (CustomColumn $c): bool => $c->isNormalizedMultiText()));
    }

    public function findSupportedById(int $id): ?CustomColumn
    {
        foreach ($this->supportedColumns() as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }

        return null;
    }

    /** @return list<string> Valeurs (ex. étagères) associées à un livre, triées. */
    public function valuesForBook(CustomColumn $column, int $bookId): array
    {
        $sql = "SELECT v.value FROM {$column->valueTable()} v "
            . "JOIN {$column->linkTable()} l ON l.value = v.id "
            . 'WHERE l.book = ? ORDER BY v.value COLLATE NOCASE';
        $statement = $this->connection->prepare($sql);
        $statement->execute([$bookId]);

        return array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Toutes les valeurs distinctes d'une colonne avec le nombre de livres (pour la navigation par
     * facette). Comptage non filtré par visibilité — acceptable pour un usage familial.
     *
     * @return list<array{value: string, count: int}>
     */
    public function distinctValues(CustomColumn $column): array
    {
        $sql = "SELECT v.value AS value, COUNT(l.id) AS cnt FROM {$column->valueTable()} v "
            . "LEFT JOIN {$column->linkTable()} l ON l.value = v.id "
            . 'GROUP BY v.id ORDER BY v.value COLLATE NOCASE';
        $statement = $this->connection->query($sql);
        if ($statement === false) {
            return [];
        }

        return array_map(
            static fn (array $row): array => ['value' => (string) $row['value'], 'count' => (int) $row['cnt']],
            $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    private function tableExists(string $name): bool
    {
        $statement = $this->connection->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $statement->execute([$name]);

        return $statement->fetchColumn() !== false;
    }
}
