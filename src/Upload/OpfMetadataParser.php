<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;
use App\Catalog\Identifier;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

/**
 * Parse le bloc OPF (Dublin Core) d'un EPUB (cahier des charges §6.1). Pur et testable : prend le
 * XML de l'OPF, retourne les métadonnées + le href de couverture (résolu ensuite dans l'archive par
 * {@see EpubMetadataExtractor}). Gère EPUB 2 (opf:role/file-as, meta calibre:*) comme les champs
 * dc: communs à EPUB 3.
 */
final class OpfMetadataParser
{
    private const NS_DC = 'http://purl.org/dc/elements/1.1/';
    private const NS_OPF = 'http://www.idpf.org/2007/opf';

    public function parse(string $opfXml, string $fallbackTitle): OpfResult
    {
        $document = Xml::load($opfXml);
        if ($document === null) {
            return new OpfResult(BookMetadata::create(title: $fallbackTitle));
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('dc', self::NS_DC);
        $xpath->registerNamespace('opf', self::NS_OPF);

        $seriesIndex = $this->metaContent($xpath, 'calibre:series_index');

        $metadata = BookMetadata::create(
            title: $this->firstText($xpath, '//dc:title') ?? $fallbackTitle,
            authors: $this->creators($xpath),
            series: $this->metaContent($xpath, 'calibre:series'),
            seriesIndex: $seriesIndex !== null ? (float) $seriesIndex : 1.0,
            publisher: $this->firstText($xpath, '//dc:publisher'),
            tags: $this->allText($xpath, '//dc:subject'),
            languages: array_map(LanguageCodes::toIso6392(...), $this->allText($xpath, '//dc:language')),
            comment: $this->firstText($xpath, '//dc:description'),
            identifiers: $this->identifiers($xpath),
            pubdate: $this->date($xpath),
        );

        return new OpfResult(
            $metadata,
            $this->coverHref($xpath),
            $this->firstSpineHref($xpath),
            $this->firstImageHref($xpath),
        );
    }

    /** Href (relatif à l'OPF) du premier document listé dans le spine, via son idref → manifeste. */
    private function firstSpineHref(DOMXPath $xpath): ?string
    {
        $itemref = $xpath->query("//*[local-name()='spine']/*[local-name()='itemref'][1]")?->item(0);
        if (!$itemref instanceof DOMElement) {
            return null;
        }
        $idref = trim($itemref->getAttribute('idref'));
        if ($idref === '') {
            return null;
        }

        return $this->manifestHref($xpath, "//*[local-name()='item'][@id=" . self::xpathLiteral($idref) . ']');
    }

    /** Href (relatif à l'OPF) de la première image déclarée dans le manifeste (ordre document). */
    private function firstImageHref(DOMXPath $xpath): ?string
    {
        return $this->manifestHref($xpath, "(//*[local-name()='item'][starts-with(@media-type, 'image/')])[1]");
    }

    /** @return list<string> */
    private function creators(DOMXPath $xpath): array
    {
        $authors = [];
        foreach ($this->nodes($xpath, '//dc:creator') as $node) {
            // Ignore les rôles non-auteur explicites (ex. illustrateur), garde tout le reste.
            $role = $node->getAttributeNS(self::NS_OPF, 'role');
            if ($role !== '' && $role !== 'aut') {
                continue;
            }
            $name = trim($node->textContent);
            if ($name !== '') {
                $authors[] = $name;
            }
        }

        return $authors;
    }

    /** @return list<Identifier> */
    private function identifiers(DOMXPath $xpath): array
    {
        $identifiers = [];
        foreach ($this->nodes($xpath, '//dc:identifier') as $node) {
            $value = trim($node->textContent);
            if ($value === '') {
                continue;
            }
            $scheme = strtolower($node->getAttributeNS(self::NS_OPF, 'scheme'));
            // Certains EPUB préfixent la valeur (ex. "urn:isbn:123") : on nettoie.
            if ($scheme === '' && preg_match('/^urn:([a-z0-9]+):(.+)$/i', $value, $m) === 1) {
                $scheme = strtolower($m[1]);
                $value = $m[2];
            }
            $identifiers[] = new Identifier($scheme !== '' ? $scheme : 'unknown', $value);
        }

        return $identifiers;
    }

    private function coverHref(DOMXPath $xpath): ?string
    {
        // Stratégie EPUB 2 : <meta name="cover" content="ID"> → item du manifeste correspondant.
        $coverId = $this->metaContent($xpath, 'cover');
        if ($coverId !== null) {
            $href = $this->manifestHref($xpath, "//*[local-name()='item'][@id=" . self::xpathLiteral($coverId) . ']');
            if ($href !== null) {
                return $href;
            }
        }

        // Stratégie EPUB 3 : item du manifeste avec properties="cover-image".
        $href = $this->manifestHref($xpath, "//*[local-name()='item'][contains(concat(' ', normalize-space(@properties), ' '), ' cover-image ')]");
        if ($href !== null) {
            return $href;
        }

        // Repli : premier item image dont l'id contient "cover".
        return $this->manifestHref(
            $xpath,
            "//*[local-name()='item'][starts-with(@media-type, 'image/')][contains(translate(@id, 'COVER', 'cover'), 'cover')]",
        );
    }

    private function manifestHref(DOMXPath $xpath, string $query): ?string
    {
        $node = $xpath->query($query)?->item(0);
        if (!$node instanceof DOMElement) {
            return null;
        }
        $href = trim($node->getAttribute('href'));

        return $href === '' ? null : $href;
    }

    private function metaContent(DOMXPath $xpath, string $name): ?string
    {
        $node = $xpath->query("//*[local-name()='meta'][@name=" . self::xpathLiteral($name) . ']')?->item(0);
        if (!$node instanceof DOMElement) {
            return null;
        }
        $content = trim($node->getAttribute('content'));

        return $content === '' ? null : $content;
    }

    private function date(DOMXPath $xpath): ?DateTimeImmutable
    {
        $raw = $this->firstText($xpath, '//dc:date');
        if ($raw === null) {
            return null;
        }
        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            return null;
        }
    }

    private function firstText(DOMXPath $xpath, string $query): ?string
    {
        $node = $this->nodes($xpath, $query)[0] ?? null;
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

    /** Échappe une valeur pour l'insérer littéralement dans une expression XPath. */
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
