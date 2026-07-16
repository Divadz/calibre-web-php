<?php

declare(strict_types=1);

namespace App\Catalog;

use DateTimeImmutable;

/** Projection légère utilisée pour les listes/résultats de recherche (pas de tags/formats/commentaire). */
final class BookSummary
{
    /**
     * @param list<string> $authorNames
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly array $authorNames,
        public readonly ?string $seriesName,
        public readonly ?float $seriesIndex,
        public readonly ?int $rating,
        public readonly bool $hasCover,
        public readonly string $path,
        public readonly DateTimeImmutable $timestamp,
    ) {
    }
}
