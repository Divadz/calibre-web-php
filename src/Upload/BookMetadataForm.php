<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;
use App\Catalog\Identifier;
use DateTimeImmutable;
use Throwable;

/**
 * Construit un {@see BookMetadata} à partir des champs bruts du formulaire d'édition web (§5.6).
 * Pur et testable — aucune dépendance à la requête HTTP. Conventions de saisie :
 * - auteurs séparés par « & » (convention Calibre) ;
 * - tags et langues séparés par des virgules ;
 * - note saisie en étoiles 0..5, convertie en 0..10 (demi-étoiles Calibre) ;
 * - identifiants : une ligne « type:valeur » par identifiant.
 */
final class BookMetadataForm
{
    /**
     * @param array<string, mixed> $post
     */
    public static function fromPost(array $post): BookMetadata
    {
        $ratingStars = self::string($post, 'rating');

        return BookMetadata::create(
            title: self::string($post, 'title'),
            authors: self::splitBy('&', self::string($post, 'authors')),
            series: self::stringOrNull($post, 'series'),
            seriesIndex: self::float($post, 'series_index', 1.0),
            publisher: self::stringOrNull($post, 'publisher'),
            tags: self::splitBy(',', self::string($post, 'tags')),
            languages: array_map(LanguageCodes::toIso6392(...), self::splitBy(',', self::string($post, 'languages'))),
            rating: $ratingStars === '' ? null : max(0, min(5, (int) $ratingStars)) * 2,
            comment: self::stringOrNull($post, 'comment'),
            identifiers: self::identifiers(self::string($post, 'identifiers')),
            pubdate: self::date(self::string($post, 'pubdate')),
            titleSort: self::stringOrNull($post, 'title_sort'),
            authorSort: self::stringOrNull($post, 'author_sort'),
        );
    }

    /**
     * @param list<string> $separators
     * @return list<string>
     */
    private static function splitBy(string $separator, string $value): array
    {
        if (trim($value) === '') {
            return [];
        }

        $parts = array_map('trim', explode($separator, $value));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /** @return list<Identifier> */
    private static function identifiers(string $value): array
    {
        $identifiers = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$type, $val] = explode(':', $line, 2);
            $identifiers[] = new Identifier(trim($type), trim($val));
        }

        return $identifiers;
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $post */
    private static function string(array $post, string $key): string
    {
        $value = $post[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string, mixed> $post */
    private static function stringOrNull(array $post, string $key): ?string
    {
        $value = trim(self::string($post, $key));

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $post */
    private static function float(array $post, string $key, float $default): float
    {
        $value = trim(self::string($post, $key));

        return $value === '' ? $default : (float) str_replace(',', '.', $value);
    }
}
