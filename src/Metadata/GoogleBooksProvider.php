<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Catalog\Identifier;
use App\Conversion\HttpClient;
use JsonException;

/**
 * Recherche de métadonnées via l'API Google Books « volumes » (cahier des charges §7.1). Sans clé,
 * Google attribue les requêtes à un projet mutualisé dont le quota journalier est chroniquement
 * épuisé (429) : une clé API (gratuite, ~1000 req/jour sur un projet dédié) est donc recommandée et
 * passée via `&key=`. En son absence, préférer {@see OpenLibraryProvider} (voir la composition dans
 * index.php). Le transport HTTP est injecté ({@see HttpClient}) pour permettre un test sans réseau.
 */
final class GoogleBooksProvider implements MetadataProvider
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?string $apiKey = null,
        private readonly string $endpoint = 'https://www.googleapis.com/books/v1/volumes',
        private readonly int $maxAttempts = 4,
        private readonly int $retryDelayMicros = 400_000,
        private readonly ?string $languageRestriction = 'fr',
    ) {
    }

    public function name(): string
    {
        return 'google-books';
    }

    public function search(string $query, int $limit = 5): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $url = $this->endpoint
            . '?q=' . rawurlencode($query)
            . '&maxResults=' . max(1, min(20, $limit))
            . '&printType=books';
        // Biais linguistique (§7.1) : Google géolocalise par IP serveur (Allemagne chez IONOS) et
        // renvoie sinon des éditions allemandes ; on privilégie les éditions françaises.
        if ($this->languageRestriction !== null && $this->languageRestriction !== '') {
            $url .= '&langRestrict=' . rawurlencode($this->languageRestriction);
        }
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $url .= '&key=' . rawurlencode($this->apiKey);
        }

        // L'API Google Books renvoie fréquemment des 503 « backendFailed » intermittents : on réessaie
        // quelques fois sur erreur serveur (5xx) avec une courte temporisation croissante.
        $response = null;
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                $response = $this->http->send('GET', $url);
            } catch (\Throwable) {
                return [];
            }
            if ($response['status'] < 500) {
                break;
            }
            if ($attempt < $this->maxAttempts && $this->retryDelayMicros > 0) {
                usleep($this->retryDelayMicros * $attempt);
            }
        }
        if ($response === null || $response['status'] >= 300) {
            return [];
        }

        try {
            $data = json_decode($response['body'] === '' ? '{}' : $response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        $results = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            $info = is_array($item) ? ($item['volumeInfo'] ?? null) : null;
            if (is_array($info)) {
                $results[] = $this->toMetadata($info);
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $info
     */
    private function toMetadata(array $info): ExternalMetadata
    {
        $title = trim((string) ($info['title'] ?? ''));
        if (($info['subtitle'] ?? '') !== '') {
            $title = trim($title . ' : ' . (string) $info['subtitle']);
        }

        return new ExternalMetadata(
            title: $title,
            authors: $this->stringList($info['authors'] ?? []),
            publisher: $this->nullableString($info['publisher'] ?? null),
            publishedDate: $this->nullableString($info['publishedDate'] ?? null),
            description: $this->nullableString($info['description'] ?? null),
            categories: $this->stringList($info['categories'] ?? []),
            thumbnailUrl: $this->thumbnail($info['imageLinks'] ?? null),
            identifiers: $this->identifiers($info['industryIdentifiers'] ?? []),
        );
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        $out = [];
        foreach ((array) $value as $item) {
            $s = trim((string) $item);
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return $out;
    }

    /**
     * @param mixed $identifiers
     * @return list<Identifier>
     */
    private function identifiers(mixed $identifiers): array
    {
        $out = [];
        foreach ((array) $identifiers as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type = (string) ($entry['type'] ?? '');
            $value = trim((string) ($entry['identifier'] ?? ''));
            if ($value === '') {
                continue;
            }
            // ISBN_10 / ISBN_13 → « isbn » (Calibre) ; les autres types conservent leur nom en minuscules.
            $normalized = str_starts_with($type, 'ISBN') ? 'isbn' : strtolower($type ?: 'other');
            $out[] = new Identifier($normalized, $value);
        }

        return $out;
    }

    /**
     * @param mixed $imageLinks
     */
    private function thumbnail(mixed $imageLinks): ?string
    {
        if (!is_array($imageLinks)) {
            return null;
        }
        $url = $imageLinks['thumbnail'] ?? $imageLinks['smallThumbnail'] ?? null;
        if (!is_string($url) || $url === '') {
            return null;
        }

        // Google renvoie souvent des URL http:// : forcer https pour éviter le contenu mixte.
        return str_starts_with($url, 'http://') ? 'https://' . substr($url, 7) : $url;
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
