<?php

declare(strict_types=1);

namespace App\Catalog;

use PDO;

/**
 * Suggestions d'auto-complétion pour l'édition de métadonnées (§5.6) : renvoie les valeurs déjà
 * présentes en base pour un champ donné (auteurs, série, éditeur, tags, langue), filtrées par une
 * sous-chaîne saisie. La saisie reste libre côté formulaire — ces suggestions ne sont qu'une aide.
 *
 * Sécurité : le champ demandé est résolu via une **liste blanche** (table + colonne) ; jamais de nom
 * de table/colonne issu de l'entrée utilisateur. La valeur cherchée est liée en paramètre, avec
 * échappement des métacaractères LIKE.
 */
final class SuggestionRepository
{
    /** @var array<string, array{0: string, 1: string}> champ public => [table, colonne] */
    private const array SOURCES = [
        'authors' => ['authors', 'name'],
        'series' => ['series', 'name'],
        'publishers' => ['publishers', 'name'],
        'tags' => ['tags', 'name'],
        'languages' => ['languages', 'lang_code'],
    ];

    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    /**
     * @return list<string> Valeurs distinctes correspondant à $query (au plus $limit), les
     *   correspondances par préfixe d'abord, puis par ordre alphabétique.
     */
    public function suggest(string $field, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '' || !isset(self::SOURCES[$field])) {
            return [];
        }

        [$table, $column] = self::SOURCES[$field];
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);

        $statement = $this->connection->prepare(
            "SELECT DISTINCT {$column} AS value
             FROM {$table}
             WHERE {$column} LIKE :contains ESCAPE '\\'
             ORDER BY CASE WHEN {$column} LIKE :prefix ESCAPE '\\' THEN 0 ELSE 1 END, {$column}
             LIMIT :lim",
        );
        $statement->bindValue(':contains', '%' . $escaped . '%');
        $statement->bindValue(':prefix', $escaped . '%');
        $statement->bindValue(':lim', max(1, min(50, $limit)), PDO::PARAM_INT);
        $statement->execute();

        return array_values(array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN)));
    }
}
