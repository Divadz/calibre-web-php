<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;
use App\Catalog\Identifier;
use DOMElement;
use DOMXPath;

/**
 * Parse un fichier FB2 (cahier des charges §6.2) — module le plus simple : un seul XML, couverture
 * incluse en base64 dans un élément <binary>. Entièrement pur et testable (prend le XML, retourne
 * métadonnées + octets de couverture).
 */
final class Fb2MetadataParser
{
    private const NS_FB = 'http://www.gribuser.ru/xml/fictionbook/2.0';
    private const NS_XLINK = 'http://www.w3.org/1999/xlink';

    public function parse(string $xml, string $fallbackTitle): ExtractedMetadata
    {
        $document = Xml::load($xml);
        if ($document === null) {
            return new ExtractedMetadata(BookMetadata::create(title: $fallbackTitle));
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('fb', self::NS_FB);
        $xpath->registerNamespace('xlink', self::NS_XLINK);

        $lang = $this->firstText($xpath, '//fb:title-info/fb:lang');
        $sequence = $xpath->query('//fb:title-info/fb:sequence')?->item(0);

        $metadata = BookMetadata::create(
            title: $this->firstText($xpath, '//fb:title-info/fb:book-title') ?? $fallbackTitle,
            authors: $this->authors($xpath),
            series: $sequence instanceof DOMElement ? $this->blankToNull($sequence->getAttribute('name')) : null,
            seriesIndex: $sequence instanceof DOMElement && $sequence->getAttribute('number') !== ''
                ? (float) $sequence->getAttribute('number')
                : 1.0,
            publisher: $this->firstText($xpath, '//fb:publish-info/fb:publisher'),
            tags: $this->allText($xpath, '//fb:title-info/fb:genre'),
            languages: $lang !== null ? [LanguageCodes::toIso6392($lang)] : [],
            comment: $this->firstText($xpath, '//fb:title-info/fb:annotation'),
            identifiers: $this->identifiers($xpath),
        );

        return new ExtractedMetadata($metadata, $this->cover($xpath));
    }

    /** @return list<string> */
    private function authors(DOMXPath $xpath): array
    {
        $authors = [];
        foreach ($this->nodes($xpath, '//fb:title-info/fb:author') as $author) {
            $parts = [];
            foreach (['fb:first-name', 'fb:middle-name', 'fb:last-name'] as $part) {
                $text = $this->firstText($xpath, $part, $author);
                if ($text !== null) {
                    $parts[] = $text;
                }
            }
            if ($parts === []) {
                $nickname = $this->firstText($xpath, 'fb:nickname', $author);
                if ($nickname !== null) {
                    $parts[] = $nickname;
                }
            }
            if ($parts !== []) {
                $authors[] = implode(' ', $parts);
            }
        }

        return $authors;
    }

    /** @return list<Identifier> */
    private function identifiers(DOMXPath $xpath): array
    {
        $isbn = $this->firstText($xpath, '//fb:publish-info/fb:isbn');

        return $isbn !== null ? [new Identifier('isbn', $isbn)] : [];
    }

    private function cover(DOMXPath $xpath): ?string
    {
        $node = $xpath->query('//fb:title-info/fb:coverpage/fb:image')?->item(0);
        if (!$node instanceof DOMElement) {
            return null;
        }

        $href = $node->getAttributeNS(self::NS_XLINK, 'href');
        if ($href === '') {
            $href = $node->getAttribute('href'); // certains FB2 omettent le préfixe xlink
        }
        $id = ltrim($href, '#');
        if ($id === '') {
            return null;
        }

        $binary = $xpath->query('//fb:binary[@id=' . self::xpathLiteral($id) . ']')?->item(0);
        if (!$binary instanceof DOMElement) {
            return null;
        }

        $decoded = base64_decode(trim($binary->textContent), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }

    private function firstText(DOMXPath $xpath, string $query, ?DOMElement $context = null): ?string
    {
        $node = ($context !== null ? $xpath->query($query, $context) : $xpath->query($query))?->item(0);
        if ($node === null) {
            return null;
        }
        $text = trim($node->textContent);

        return $text === '' ? null : $text;
    }

    /** @return list<string> */
    private function allText(DOMXPath $xpath, string $query): array
    {
        $values = [];
        foreach ($this->nodes($xpath, $query) as $node) {
            $text = trim($node->textContent);
            if ($text !== '') {
                $values[] = $text;
            }
        }

        return $values;
    }

    /** @return list<DOMElement> */
    private function nodes(DOMXPath $xpath, string $query): array
    {
        $result = [];
        $list = $xpath->query($query);
        if ($list === false) {
            return [];
        }
        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $result[] = $node;
            }
        }

        return $result;
    }

    private function blankToNull(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function xpathLiteral(string $value): string
    {
        if (!str_contains($value, "'")) {
            return "'{$value}'";
        }
        if (!str_contains($value, '"')) {
            return "\"{$value}\"";
        }

        return "concat('" . str_replace("'", "',\"'\",'", $value) . "')";
    }
}
