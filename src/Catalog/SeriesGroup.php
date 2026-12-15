<?php

declare(strict_types=1);

namespace App\Catalog;

/** Une série et ses tomes, dans l'ordre de la série (vue Manga). Nom null = groupe « Sans série ». */
final class SeriesGroup
{
    /**
     * Ordre de préférence du format téléchargé par « Tout télécharger » : formats BD d'abord,
     * puis livres numériques. Un format absent de la liste passe après, dans l'ordre alphabétique.
     */
    private const array FORMAT_PREFERENCE = ['CBZ', 'CBR', 'CB7', 'EPUB', 'KEPUB', 'AZW3', 'MOBI', 'PDF'];

    /**
     * @param list<BookSummary> $books
     */
    public function __construct(
        public readonly ?string $name,
        public readonly array $books,
    ) {
    }

    /**
     * Regroupe des livres déjà triés par série (cf. CalibreRepository::listByTagForSeries) :
     * les livres consécutifs d'une même série forment un groupe ; les livres sans série sont
     * rassemblés dans un unique groupe placé en dernier.
     *
     * @param list<BookSummary> $books
     * @return list<self>
     */
    public static function group(array $books): array
    {
        $groups = [];
        $withoutSeries = [];
        $currentName = null;
        $current = [];

        foreach ($books as $book) {
            if ($book->seriesName === null) {
                $withoutSeries[] = $book;
                continue;
            }
            if ($current !== [] && mb_strtolower($book->seriesName) !== mb_strtolower((string) $currentName)) {
                $groups[] = new self($currentName, $current);
                $current = [];
            }
            $currentName = $current === [] ? $book->seriesName : $currentName;
            $current[] = $book;
        }
        if ($current !== []) {
            $groups[] = new self($currentName, $current);
        }
        if ($withoutSeries !== []) {
            $groups[] = new self(null, $withoutSeries);
        }

        return $groups;
    }

    /** @param list<string> $formats */
    public static function preferredFormat(array $formats): ?string
    {
        if ($formats === []) {
            return null;
        }
        $rank = static function (string $format): array {
            $position = array_search(strtoupper($format), self::FORMAT_PREFERENCE, true);

            return [$position === false ? PHP_INT_MAX : $position, strtoupper($format)];
        };
        usort($formats, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return $formats[0];
    }

    /**
     * URL de téléchargement d'un exemplaire de chaque tome (format préféré), dans l'ordre de la série.
     * Les tomes sans aucun fichier sont ignorés.
     *
     * @return list<string>
     */
    public function downloadUrls(): array
    {
        $urls = [];
        foreach ($this->books as $book) {
            $format = self::preferredFormat($book->formats);
            if ($format !== null) {
                $urls[] = "/download/{$book->id}/{$format}";
            }
        }

        return $urls;
    }

    public function firstBook(): BookSummary
    {
        return $this->books[0];
    }
}
