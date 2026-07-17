<?php

declare(strict_types=1);

namespace App\Catalog;

use DateTimeImmutable;

/**
 * Métadonnées standard éditables d'un livre (cahier des charges §5.6, périmètre MVP du Lot 4 :
 * hors colonnes personnalisées). Value object partagé par la création (upload) et l'édition.
 * Les listes sont normalisées (trim, dédoublonnage, valeurs vides retirées) à la construction.
 */
final class BookMetadata
{
    /**
     * @param list<string> $authors    Au moins un auteur ; normalisé sur ['Unknown'] si vide.
     * @param list<string> $tags
     * @param list<string> $languages  Codes ISO 639-2 (ex. "fra", "eng") tels que stockés par Calibre.
     * @param list<Identifier> $identifiers
     */
    public function __construct(
        public readonly string $title,
        public readonly array $authors,
        public readonly ?string $series,
        public readonly float $seriesIndex,
        public readonly ?string $publisher,
        public readonly array $tags,
        public readonly array $languages,
        /** Note Calibre sur 0..10 (demi-étoiles) ; null = pas de note. */
        public readonly ?int $rating,
        public readonly ?string $comment,
        public readonly array $identifiers,
        public readonly ?DateTimeImmutable $pubdate,
        /** Clés de tri saisies manuellement ; null = recalcul automatique (title_sort / author_sort). */
        public readonly ?string $titleSort = null,
        public readonly ?string $authorSort = null,
    ) {
    }

    /**
     * Construit une instance en nettoyant les entrées brutes (formulaire ou extraction de fichier).
     *
     * @param list<string> $authors
     * @param list<string> $tags
     * @param list<string> $languages
     * @param list<Identifier> $identifiers
     */
    public static function create(
        string $title,
        array $authors = [],
        ?string $series = null,
        float $seriesIndex = 1.0,
        ?string $publisher = null,
        array $tags = [],
        array $languages = [],
        ?int $rating = null,
        ?string $comment = null,
        array $identifiers = [],
        ?DateTimeImmutable $pubdate = null,
        ?string $titleSort = null,
        ?string $authorSort = null,
    ): self {
        $title = trim($title);
        if ($title === '') {
            $title = 'Unknown';
        }

        $authors = self::cleanList($authors);
        if ($authors === []) {
            $authors = ['Unknown'];
        }

        $series = self::nullIfBlank($series);
        $publisher = self::nullIfBlank($publisher);
        $comment = $comment === null ? null : (trim($comment) === '' ? null : $comment);

        return new self(
            title: $title,
            authors: $authors,
            series: $series,
            seriesIndex: $series === null ? 1.0 : $seriesIndex,
            publisher: $publisher,
            tags: self::cleanList($tags),
            languages: self::cleanList($languages),
            rating: $rating === null ? null : max(0, min(10, $rating)),
            comment: $comment,
            identifiers: self::cleanIdentifiers($identifiers),
            pubdate: $pubdate,
            titleSort: self::nullIfBlank($titleSort),
            authorSort: self::nullIfBlank($authorSort),
        );
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function cleanList(array $values): array
    {
        $seen = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value !== '' && !in_array($value, $seen, true)) {
                $seen[] = $value;
            }
        }

        return $seen;
    }

    /**
     * @param list<Identifier> $identifiers
     * @return list<Identifier>
     */
    private static function cleanIdentifiers(array $identifiers): array
    {
        $result = [];
        $seenTypes = [];
        foreach ($identifiers as $identifier) {
            $type = strtolower(trim($identifier->type));
            $value = trim($identifier->value);
            // La table `identifiers` a une contrainte UNIQUE(book, type) : un seul id par type.
            if ($type !== '' && $value !== '' && !in_array($type, $seenTypes, true)) {
                $seenTypes[] = $type;
                $result[] = new Identifier($type, $value);
            }
        }

        return $result;
    }

    private static function nullIfBlank(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
