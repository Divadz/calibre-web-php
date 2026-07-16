<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;
use DOMXPath;
use ZipArchive;

/**
 * Extrait les métadonnées et la couverture d'un EPUB (cahier des charges §6.1) : ouverture de
 * l'archive ZIP, lecture de META-INF/container.xml pour localiser l'OPF, délégation du parsing à
 * {@see OpfMetadataParser}, puis lecture des octets de couverture (href résolu relativement à l'OPF).
 */
final class EpubMetadataExtractor implements MetadataExtractor
{
    public function __construct(
        private readonly OpfMetadataParser $opfParser = new OpfMetadataParser(),
    ) {
    }

    /** @return list<string> */
    public function supportedExtensions(): array
    {
        return ['epub'];
    }

    public function extract(string $filePath, string $fallbackTitle): ExtractedMetadata
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return new ExtractedMetadata(BookMetadata::create(title: $fallbackTitle));
        }

        try {
            $opfPath = $this->locateOpf($zip);
            if ($opfPath === null) {
                return new ExtractedMetadata(BookMetadata::create(title: $fallbackTitle));
            }

            $opfXml = (string) $zip->getFromName($opfPath);
            $result = $this->opfParser->parse($opfXml, $fallbackTitle);

            return new ExtractedMetadata($result->metadata, $this->resolveCover($zip, $opfPath, $result));
        } finally {
            $zip->close();
        }
    }

    /**
     * Résout les octets de couverture en cascade (cahier des charges §6.1) : couverture explicite,
     * puis image de la première page du spine (motif « page de couverture » des vieux EPUB Calibre),
     * puis première image du manifeste en dernier repli.
     */
    private function resolveCover(ZipArchive $zip, string $opfPath, OpfResult $result): ?string
    {
        // 1. Couverture explicitement déclarée.
        if ($result->coverHref !== null) {
            $bytes = $zip->getFromName($this->resolveRelative($opfPath, $result->coverHref));
            if ($bytes !== false && $bytes !== '') {
                return $bytes;
            }
        }

        // 2. Image contenue dans le premier document du spine (page de couverture).
        if ($result->firstSpineHref !== null) {
            $spinePath = $this->resolveRelative($opfPath, $result->firstSpineHref);
            $xhtml = $zip->getFromName($spinePath);
            if ($xhtml !== false) {
                $imageHref = $this->firstImageInMarkup($xhtml);
                if ($imageHref !== null) {
                    $bytes = $zip->getFromName($this->resolveRelative($spinePath, $imageHref));
                    if ($bytes !== false && $bytes !== '') {
                        return $bytes;
                    }
                }
            }
        }

        // 3. Dernier repli : première image du manifeste.
        if ($result->firstImageHref !== null) {
            $bytes = $zip->getFromName($this->resolveRelative($opfPath, $result->firstImageHref));
            if ($bytes !== false && $bytes !== '') {
                return $bytes;
            }
        }

        return null;
    }

    /** Premier href d'image trouvé dans du (X)HTML : attribut src ou xlink:href pointant une image. */
    private function firstImageInMarkup(string $markup): ?string
    {
        if (preg_match('/(?:src|xlink:href)\s*=\s*["\']([^"\']+\.(?:jpe?g|png|gif|webp))["\']/i', $markup, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /** Lit META-INF/container.xml pour trouver le chemin du fichier OPF (rootfile full-path). */
    private function locateOpf(ZipArchive $zip): ?string
    {
        $containerXml = $zip->getFromName('META-INF/container.xml');
        if ($containerXml !== false) {
            $document = Xml::load($containerXml);
            if ($document !== null) {
                $node = (new DOMXPath($document))->query("//*[local-name()='rootfile']/@full-path")?->item(0);
                $path = $node?->nodeValue;
                if ($path !== null && trim($path) !== '') {
                    return ltrim(trim($path), '/');
                }
            }
        }

        // Repli : cherche le premier .opf de l'archive.
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with(strtolower($name), '.opf')) {
                return $name;
            }
        }

        return null;
    }

    /** Résout un href relatif à l'OPF en chemin d'archive normalisé (gère les "../"). */
    private function resolveRelative(string $opfPath, string $href): string
    {
        $href = ltrim($href, '/');
        $base = str_contains($opfPath, '/') ? substr($opfPath, 0, strrpos($opfPath, '/')) : '';
        $segments = $base === '' ? [] : explode('/', $base);

        foreach (explode('/', $href) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }
}
