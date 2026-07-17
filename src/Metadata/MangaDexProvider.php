<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Conversion\HttpClient;
use JsonException;

/**
 * Recherche de métadonnées via l'API MangaDex (cahier des charges §7.1), spécialisée mangas et BD
 * asiatiques — pertinente pour la bibliothèque réelle (fortement composée de mangas). API JSON
 * publique et sans clé. On demande l'inclusion des relations auteur et couverture pour éviter des
 * appels supplémentaires. Le transport HTTP est injecté ({@see HttpClient}) pour tester sans réseau.
 */
final class MangaDexProvider implements MetadataProvider
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $endpoint = 'https://api.mangadex.org',
        private readonly string $uploadsBaseUrl = 'https://uploads.mangadex.org',
    ) {
    }

    public function name(): string
    {
        return 'mangadex';
    }

    public function search(string $query, int $limit = 5): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $url = $this->endpoint . '/manga?title=' . rawurlencode($query)
            . '&limit=' . max(1, min(20, $limit))
            . '&includes[]=author&includes[]=artist&includes[]=cover_art'
            . '&contentRating[]=safe&contentRating[]=suggestive';

        try {
            $response = $this->http->send('GET', $url, null, ['User-Agent' => 'calibre-web-php/1.0']);
        } catch (\Throwable) {
            return [];
        }
        if ($response['status'] >= 300) {
            return [];
        }

        try {
            $data = json_decode($response['body'] === '' ? '{}' : $response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        $results = [];
        foreach ((array) ($data['data'] ?? []) as $manga) {
            if (is_array($manga)) {
                $meta = $this->toMetadata($manga);
                if ($meta !== null) {
                    $results[] = $meta;
                }
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $manga
     */
    private function toMetadata(array $manga): ?ExternalMetadata
    {
        $attributes = is_array($manga['attributes'] ?? null) ? $manga['attributes'] : [];
        $title = $this->localized($attributes['title'] ?? []);
        if ($title === null) {
            // Repli sur les titres alternatifs (souvent le titre romanisé ou anglais).
            foreach ((array) ($attributes['altTitles'] ?? []) as $alt) {
                $title = $this->localized(is_array($alt) ? $alt : []);
                if ($title !== null) {
                    break;
                }
            }
        }
        if ($title === null) {
            return null;
        }

        $relationships = (array) ($manga['relationships'] ?? []);
        $year = $attributes['year'] ?? null;

        return new ExternalMetadata(
            title: $title,
            authors: $this->authors($relationships),
            publisher: null,
            publishedDate: is_int($year) || (is_string($year) && $year !== '') ? (string) $year : null,
            description: $this->localized($attributes['description'] ?? []),
            categories: $this->tags($attributes['tags'] ?? []),
            thumbnailUrl: $this->cover((string) ($manga['id'] ?? ''), $relationships),
            identifiers: [],
        );
    }

    /**
     * Choisit une valeur dans une map localisée MangaDex (fr → en → ja-ro → première dispo).
     *
     * @param array<string, mixed> $map
     */
    private function localized(array $map): ?string
    {
        foreach (['fr', 'en', 'ja-ro', 'ja'] as $lang) {
            $value = $map[$lang] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        foreach ($map as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $relationships
     * @return list<string>
     */
    private function authors(array $relationships): array
    {
        $out = [];
        foreach ($relationships as $rel) {
            if (!is_array($rel) || !in_array($rel['type'] ?? '', ['author', 'artist'], true)) {
                continue;
            }
            $name = is_array($rel['attributes'] ?? null) ? ($rel['attributes']['name'] ?? null) : null;
            if (is_string($name) && trim($name) !== '' && !in_array(trim($name), $out, true)) {
                $out[] = trim($name);
            }
        }

        return $out;
    }

    /**
     * @param mixed $tags
     * @return list<string>
     */
    private function tags(mixed $tags): array
    {
        $out = [];
        foreach ((array) $tags as $tag) {
            $name = is_array($tag) && is_array($tag['attributes'] ?? null)
                ? $this->localized($tag['attributes']['name'] ?? [])
                : null;
            if ($name !== null) {
                $out[] = $name;
            }
        }

        return array_slice($out, 0, 5);
    }

    /**
     * @param list<mixed> $relationships
     */
    private function cover(string $mangaId, array $relationships): ?string
    {
        if ($mangaId === '') {
            return null;
        }
        foreach ($relationships as $rel) {
            if (is_array($rel) && ($rel['type'] ?? '') === 'cover_art') {
                $file = is_array($rel['attributes'] ?? null) ? ($rel['attributes']['fileName'] ?? null) : null;
                if (is_string($file) && $file !== '') {
                    // Vignette 256 px (suffixe officiel des couvertures MangaDex).
                    return $this->uploadsBaseUrl . '/covers/' . $mangaId . '/' . $file . '.256.jpg';
                }
            }
        }

        return null;
    }
}
