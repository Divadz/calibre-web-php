<?php

declare(strict_types=1);

namespace App\Catalog;

use DateTimeImmutable;

/** Fiche livre complète, chargée pour la page de détail (cahier des charges §5.1). */
final class Book
{
    /**
     * @param list<Author> $authors
     * @param list<string> $tags
     * @param list<string> $languages
     * @param list<Identifier> $identifiers
     * @param list<BookFormat> $formats
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly array $authors,
        public readonly ?Series $series,
        public readonly ?float $seriesIndex,
        public readonly ?string $publisher,
        public readonly ?int $rating,
        public readonly array $tags,
        public readonly array $languages,
        public readonly array $identifiers,
        public readonly ?string $comment,
        public readonly array $formats,
        public readonly string $path,
        public readonly bool $hasCover,
        public readonly string $uuid,
        public readonly DateTimeImmutable $timestamp,
        public readonly ?DateTimeImmutable $pubdate,
        public readonly DateTimeImmutable $lastModified,
        /** Clé de tri du titre (`books.sort`) et des auteurs (`books.author_sort`) — distinctes de
            l'affichage, éditables séparément (§5.6). Vides si non chargées. */
        public readonly string $titleSort = '',
        public readonly string $authorSort = '',
    ) {
    }

    public function hasFormat(string $format): bool
    {
        foreach ($this->formats as $bookFormat) {
            if (strcasecmp($bookFormat->format, $format) === 0) {
                return true;
            }
        }

        return false;
    }

    public function format(string $format): ?BookFormat
    {
        foreach ($this->formats as $bookFormat) {
            if (strcasecmp($bookFormat->format, $format) === 0) {
                return $bookFormat;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function authorNames(): array
    {
        return array_map(static fn (Author $author): string => $author->name, $this->authors);
    }
}
