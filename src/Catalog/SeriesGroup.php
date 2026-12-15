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
        return self::sortByPreference($formats)[0] ?? null;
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

    /**
     * Formats effectivement téléchargés par « Tout télécharger » (format préféré de chaque tome),
     * sans doublon, dans l'ordre de préférence.
     *
     * @return list<string>
     */
    public function downloadFormats(): array
    {
        $formats = [];
        foreach ($this->books as $book) {
            $format = self::preferredFormat($book->formats);
            if ($format !== null) {
                $formats[$format] = true;
            }
        }

        return self::sortByPreference(array_keys($formats));
    }

    /** Libellé du format à télécharger : le format s'il est unique, « Divers » s'il y en a plusieurs (null si aucun). */
    public function downloadFormatLabel(): ?string
    {
        $formats = $this->downloadFormats();

        return match (count($formats)) {
            0 => null,
            1 => $formats[0],
            default => 'Divers',
        };
    }

    /** Volume total en octets de « Tout télécharger » (format préféré de chaque tome). */
    public function downloadSize(): int
    {
        $total = 0;
        foreach ($this->books as $book) {
            $format = self::preferredFormat($book->formats);
            if ($format !== null) {
                $total += $book->formatSizes[$format] ?? 0;
            }
        }

        return $total;
    }

    /**
     * @param list<string> $formats
     * @return list<string>
     */
    private static function sortByPreference(array $formats): array
    {
        $rank = static function (string $format): array {
            $position = array_search(strtoupper($format), self::FORMAT_PREFERENCE, true);

            return [$position === false ? PHP_INT_MAX : $position, strtoupper($format)];
        };
        usort($formats, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return $formats;
    }

    public function firstBook(): BookSummary
    {
        return $this->books[0];
    }
}
