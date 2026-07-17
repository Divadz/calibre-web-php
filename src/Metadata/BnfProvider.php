<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Catalog\Identifier;
use App\Conversion\HttpClient;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Recherche de métadonnées via l'API SRU du catalogue général de la BnF (cahier des charges §7.1).
 * Source publique, sans clé, avec une excellente couverture des livres français (éditions FR, ISBN
 * français). Renvoie du Dublin Core (XML) que l'on convertit en {@see ExternalMetadata}. Le transport
 * HTTP est injecté ({@see HttpClient}) pour permettre un test sans réseau.
 */
final class BnfProvider implements MetadataProvider
{
    private const string NS_SRW = 'http://www.loc.gov/zing/srw/';
    private const string NS_DC = 'http://purl.org/dc/elements/1.1/';

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $endpoint = 'https://catalogue.bnf.fr/api/SRU',
    ) {
    }

    public function name(): string
    {
        return 'bnf';
    }

    public function search(string $query, int $limit = 5): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        // CQL : recherche « tous les mots » sur l'index général, guillemets inclus dans l'URL.
        $cql = 'bib.anywhere all "' . str_replace('"', ' ', $query) . '"';
        $url = $this->endpoint
            . '?version=1.2&operation=searchRetrieve&recordSchema=dublincore'
            . '&maximumRecords=' . max(1, min(20, $limit))
            . '&query=' . rawurlencode($cql);

        try {
            $response = $this->http->send('GET', $url, null, ['User-Agent' => 'calibre-web-php/1.0']);
        } catch (\Throwable) {
            return [];
        }
        if ($response['status'] >= 300 || $response['body'] === '') {
            return [];
        }

        return $this->parse($response['body']);
    }

    /**
     * @return list<ExternalMetadata>
     */
    private function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $loaded = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($loaded === false) {
            return [];
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('srw', self::NS_SRW);
        $xpath->registerNamespace('dc', self::NS_DC);

        $results = [];
        $records = $xpath->query('//srw:recordData');
        if ($records === false) {
            return [];
        }
        foreach ($records as $record) {
            $meta = $this->toMetadata($xpath, $record);
            if ($meta !== null) {
                $results[] = $meta;
            }
        }

        return $results;
    }

    private function toMetadata(DOMXPath $xpath, \DOMNode $record): ?ExternalMetadata
    {
        $title = $this->first($xpath, './/dc:title', $record);
        if ($title === null) {
            return null;
        }

        $year = null;
        foreach ($this->all($xpath, './/dc:date', $record) as $date) {
            if (preg_match('/(\d{4})/', $date, $m) === 1) {
                $year = $m[1];
                break;
            }
        }

        $identifiers = [];
        foreach ($this->all($xpath, './/dc:identifier', $record) as $id) {
            if (preg_match('/((?:97[89][- ]?)?(?:\d[- ]?){9}[\dxX])/', $id, $m) === 1) {
                $identifiers[] = new Identifier('isbn', preg_replace('/[- ]/', '', $m[1]) ?? $m[1]);
                break;
            }
        }

        return new ExternalMetadata(
            title: $title,
            authors: $this->all($xpath, './/dc:creator', $record),
            publisher: $this->first($xpath, './/dc:publisher', $record),
            publishedDate: $year,
            description: $this->first($xpath, './/dc:description', $record),
            categories: array_slice($this->all($xpath, './/dc:subject', $record), 0, 5),
            thumbnailUrl: null,
            identifiers: $identifiers,
        );
    }

    private function first(DOMXPath $xpath, string $expr, \DOMNode $context): ?string
    {
        return $this->all($xpath, $expr, $context)[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function all(DOMXPath $xpath, string $expr, \DOMNode $context): array
    {
        $nodes = $xpath->query($expr, $context);
        if ($nodes === false) {
            return [];
        }
        $out = [];
        foreach ($nodes as $node) {
            $value = trim($node->textContent);
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return $out;
    }
}
