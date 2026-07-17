<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Catalog\Identifier;
use App\Conversion\HttpClient;
use JsonException;

/**
 * Recherche de métadonnées via l'API Open Library « search.json » (cahier des charges §7.1).
 * Contrairement à Google Books, cette source est réellement sans clé et sans quota partagé, ce qui en
 * fait le fournisseur par défaut fiable pour un usage familial. Le transport HTTP est injecté
 * ({@see HttpClient}) pour permettre un test sans réseau.
 *
 * Note : `search.json` ne renvoie pas de résumé (description) — ce champ reste vide, les autres
 * métadonnées (titre, auteurs, éditeur, année, sujets, ISBN, couverture) sont exploitées.
 */
final class OpenLibraryProvider implements MetadataProvider
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $endpoint = 'https://openlibrary.org/search.json',
        private readonly string $coverBaseUrl = 'https://covers.openlibrary.org/b/id/',
    ) {
    }

    public function name(): string
    {
        return 'open-library';
    }

    public function search(string $query, int $limit = 5): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $url = $this->endpoint
            . '?q=' . rawurlencode($query)
            . '&limit=' . max(1, min(20, $limit))
            . '&fields=' . rawurlencode('title,author_name,first_publish_year,publisher,isbn,cover_i,subject,language');

        try {
            $response = $this->http->send('GET', $url);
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
        foreach ((array) ($data['docs'] ?? []) as $doc) {
            if (is_array($doc) && trim((string) ($doc['title'] ?? '')) !== '') {
                $results[] = $this->toMetadata($doc);
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $doc
     */
    private function toMetadata(array $doc): ExternalMetadata
    {
        $year = $doc['first_publish_year'] ?? null;

        return new ExternalMetadata(
            title: trim((string) $doc['title']),
            authors: $this->stringList($doc['author_name'] ?? []),
            publisher: $this->firstString($doc['publisher'] ?? []),
            publishedDate: is_int($year) || (is_string($year) && $year !== '') ? (string) $year : null,
            description: null,
            categories: array_slice($this->stringList($doc['subject'] ?? []), 0, 5),
            thumbnailUrl: $this->cover($doc['cover_i'] ?? null),
            identifiers: $this->identifiers($doc['isbn'] ?? []),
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

    private function firstString(mixed $value): ?string
    {
        return $this->stringList($value)[0] ?? null;
    }

    /**
     * @param mixed $isbns
     * @return list<Identifier>
     */
    private function identifiers(mixed $isbns): array
    {
        $isbn = $this->firstString($isbns);

        return $isbn !== null ? [new Identifier('isbn', $isbn)] : [];
    }

    private function cover(mixed $coverId): ?string
    {
        if (!is_int($coverId) && !(is_string($coverId) && ctype_digit($coverId))) {
            return null;
        }

        return $this->coverBaseUrl . (int) $coverId . '-M.jpg';
    }
}
