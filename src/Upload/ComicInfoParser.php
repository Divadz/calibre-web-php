<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;
use DOMXPath;

/**
 * Parse un ComicInfo.xml (métadonnées CIX des CBZ/CBT, cahier des charges §6.3). Pur : prend le XML,
 * retourne les métadonnées standard (la couverture provient des images de l'archive, pas de ce fichier).
 * Les champs Writer/Genre acceptent plusieurs valeurs séparées par des virgules.
 */
final class ComicInfoParser
{
    public function parse(string $xml, string $fallbackTitle): BookMetadata
    {
        $document = Xml::load($xml);
        if ($document === null) {
            return BookMetadata::create(title: $fallbackTitle);
        }

        $xpath = new DOMXPath($document);

        $series = $this->text($xpath, 'Series');
        $number = $this->text($xpath, 'Number');
        $language = $this->text($xpath, 'LanguageISO');

        return BookMetadata::create(
            title: $this->text($xpath, 'Title') ?? $series ?? $fallbackTitle,
            authors: $this->splitList($this->text($xpath, 'Writer')),
            series: $series,
            seriesIndex: $number !== null ? (float) $number : 1.0,
            publisher: $this->text($xpath, 'Publisher'),
            tags: $this->splitList($this->text($xpath, 'Genre')),
            languages: $language !== null ? [LanguageCodes::toIso6392($language)] : [],
            comment: $this->text($xpath, 'Summary'),
        );
    }

    private function text(DOMXPath $xpath, string $element): ?string
    {
        // Insensible à la casse de l'élément et indépendant d'un éventuel namespace.
        $node = $xpath->query("//*[translate(local-name(), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')=" . self::lowerLiteral($element) . ']')?->item(0);
        if ($node === null) {
            return null;
        }
        $text = trim($node->textContent);

        return $text === '' ? null : $text;
    }

    /** @return list<string> */
    private function splitList(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        $parts = array_map('trim', explode(',', $value));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function lowerLiteral(string $value): string
    {
        return "'" . strtolower($value) . "'";
    }
}
