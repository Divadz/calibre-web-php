<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\Book;
use App\Metadata\ExternalMetadata;

/**
 * Convertit une fiche livre ou un résultat de métadonnées externes en valeurs de formulaire
 * d'édition (chaînes), selon les mêmes conventions de saisie que {@see BookMetadataForm} : auteurs
 * séparés par «&nbsp;&&nbsp;», tags/langues par «&nbsp;,&nbsp;», note en étoiles 0..5, identifiants
 * «&nbsp;type:valeur&nbsp;» par ligne, date au format Y-m-d. Sert au pré-remplissage du formulaire
 * (édition normale et import de métadonnées externes, §7.1).
 */
final class BookFormValues
{
    /**
     * @return array<string, string>
     */
    public static function fromBook(Book $book): array
    {
        $identifiers = array_map(static fn ($i): string => $i->type . ':' . $i->value, $book->identifiers);

        return [
            'title' => $book->title,
            'title_sort' => $book->titleSort,
            'authors' => implode(' & ', $book->authorNames()),
            'author_sort' => $book->authorSort,
            'series' => $book->series?->name ?? '',
            'series_index' => $book->series !== null
                ? rtrim(rtrim(number_format($book->seriesIndex ?? 1.0, 2, '.', ''), '0'), '.')
                : '',
            'publisher' => $book->publisher ?? '',
            'tags' => implode(', ', $book->tags),
            'languages' => implode(', ', $book->languages),
            'rating' => $book->rating !== null ? (string) intdiv($book->rating, 2) : '',
            'comment' => $book->comment ?? '',
            'identifiers' => implode("\n", $identifiers),
            'pubdate' => $book->pubdate?->format('Y-m-d') ?? '',
        ];
    }

    /**
     * Valeurs de formulaire issues d'un résultat externe (champs non fournis par la source laissés
     * vides — série, langues, note ne sont pas retournés par Google Books).
     *
     * @return array<string, string>
     */
    public static function fromExternal(ExternalMetadata $meta): array
    {
        $identifiers = array_map(static fn ($i): string => $i->type . ':' . $i->value, $meta->identifiers);

        return [
            'title' => $meta->title,
            'title_sort' => '', // recalculé automatiquement (title_sort) à l'enregistrement
            'authors' => implode(' & ', $meta->authors),
            'author_sort' => '',
            'series' => '',
            'series_index' => '',
            'publisher' => $meta->publisher ?? '',
            'tags' => implode(', ', $meta->categories),
            'languages' => '',
            'rating' => '',
            'comment' => $meta->description ?? '',
            'identifiers' => implode("\n", $identifiers),
            'pubdate' => self::normalizeDate($meta->publishedDate),
        ];
    }

    /**
     * Fusionne des valeurs de secours (celles du livre) avec des valeurs prioritaires (l'import) :
     * une valeur d'import non vide écrase, sinon on conserve celle du livre.
     *
     * @param array<string, string> $base
     * @param array<string, string> $overlay
     * @return array<string, string>
     */
    public static function merge(array $base, array $overlay): array
    {
        $result = $base;
        foreach ($overlay as $key => $value) {
            if (trim($value) !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** Ramène une date partielle Google (« 2011 », « 2011-05 ») à un Y-m-d exploitable par <input type=date>. */
    private static function normalizeDate(?string $date): string
    {
        if ($date === null) {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $date, $m)) {
            return "{$m[1]}-{$m[2]}-01";
        }
        if (preg_match('/^(\d{4})$/', $date, $m)) {
            return "{$m[1]}-01-01";
        }

        return '';
    }
}
