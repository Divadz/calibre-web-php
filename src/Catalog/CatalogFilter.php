<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Auth\User;

/**
 * Moteur de filtrage central (cahier des charges §5.1, équivalent common_filters()) : produit
 * un fragment SQL + ses paramètres, à réutiliser identiquement par le catalogue web, OPDS et
 * l'API Kobo pour garantir des règles de visibilité cohérentes partout. Périmètre Lot 2 :
 * tags autorisés/interdits par utilisateur (déjà en base depuis le Lot 1). Langue préférée,
 * colonne personnalisée de restriction et livres archivés sont hors périmètre pour l'instant
 * (cf. cahier des charges §5.1 — à ajouter dans un lot ultérieur, ce composant est le point
 * d'extension prévu pour ça).
 */
final class CatalogFilter
{
    /**
     * @param list<string> $allowedTags
     * @param list<string> $deniedTags
     */
    private function __construct(
        private readonly array $allowedTags,
        private readonly array $deniedTags,
    ) {
    }

    public static function forUser(?User $user): self
    {
        return $user === null ? self::none() : new self($user->allowedTags, $user->deniedTags);
    }

    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Fragment autonome utilisable dans un WHERE (jamais vide, "1=1" si aucune restriction).
     * Suppose que la table principale de la requête s'appelle "books" sans alias.
     *
     * @return array{sql: string, params: list<string>}
     */
    public function sqlFragment(): array
    {
        $conditions = [];
        $params = [];

        if ($this->allowedTags !== []) {
            $placeholders = implode(',', array_fill(0, count($this->allowedTags), '?'));
            $conditions[] = <<<SQL
                EXISTS (
                    SELECT 1 FROM books_tags_link
                    JOIN tags ON tags.id = books_tags_link.tag
                    WHERE books_tags_link.book = books.id AND tags.name IN ({$placeholders})
                )
                SQL;
            array_push($params, ...$this->allowedTags);
        }

        if ($this->deniedTags !== []) {
            $placeholders = implode(',', array_fill(0, count($this->deniedTags), '?'));
            $conditions[] = <<<SQL
                NOT EXISTS (
                    SELECT 1 FROM books_tags_link
                    JOIN tags ON tags.id = books_tags_link.tag
                    WHERE books_tags_link.book = books.id AND tags.name IN ({$placeholders})
                )
                SQL;
            array_push($params, ...$this->deniedTags);
        }

        return [
            'sql' => $conditions === [] ? '1=1' : implode(' AND ', $conditions),
            'params' => $params,
        ];
    }
}
