<?php

declare(strict_types=1);

namespace App\Catalog;

/** Ordre des listes de livres (requêtes basées sur CalibreRepository::summarySelect()). */
enum BookOrder: string
{
    /**
     * Par auteur (tri Calibre « Nom, Prénom »), puis par série ou, sans série, par titre ; dans une
     * série, par numéro de tome. Les livres sans auteur passent en dernier.
     */
    case AuthorSeries = 'auteur';

    /** Ajouts les plus récents d'abord. */
    case Recent = 'recents';

    public function sql(): string
    {
        return match ($this) {
            self::AuthorSeries => "(books.author_sort IS NULL OR books.author_sort = ''),"
                . ' books.author_sort COLLATE NOCASE,'
                . ' COALESCE(series.sort, series.name, books.sort, books.title) COLLATE NOCASE,'
                . ' books.series_index,'
                . ' COALESCE(books.sort, books.title) COLLATE NOCASE',
            self::Recent => 'books.timestamp DESC',
        };
    }

    /** Ordre demandé dans l'URL (?tri=…), ordre par défaut sinon. */
    public static function fromQuery(mixed $value, self $default = self::AuthorSeries): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? $default) : $default;
    }
}
