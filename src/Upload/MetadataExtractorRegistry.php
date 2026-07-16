<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;

/**
 * Aiguille un fichier vers l'extracteur adapté à son extension (cahier des charges §6). Si aucun
 * extracteur ne gère le format, repli sur des métadonnées minimales déduites du nom de fichier.
 */
final class MetadataExtractorRegistry
{
    /** @var array<string, MetadataExtractor> indexé par extension */
    private array $byExtension = [];

    /** @param list<MetadataExtractor> $extractors */
    public function __construct(array $extractors)
    {
        foreach ($extractors as $extractor) {
            foreach ($extractor->supportedExtensions() as $extension) {
                $this->byExtension[$extension] = $extractor;
            }
        }
    }

    /** Registre par défaut couvrant les formats natifs du MVP (EPUB, FB2, CBZ, CBT). */
    public static function default(): self
    {
        return new self([
            new EpubMetadataExtractor(),
            new Fb2MetadataExtractor(),
            new ComicMetadataExtractor(),
        ]);
    }

    /** @return list<string> Extensions gérées, en minuscules. */
    public function supportedExtensions(): array
    {
        return array_keys($this->byExtension);
    }

    public function supports(string $extension): bool
    {
        return isset($this->byExtension[strtolower($extension)]);
    }

    public function extract(string $filePath, string $extension, string $fallbackTitle): ExtractedMetadata
    {
        $extractor = $this->byExtension[strtolower($extension)] ?? null;

        if ($extractor === null) {
            return new ExtractedMetadata(BookMetadata::create(title: $fallbackTitle));
        }

        return $extractor->extract($filePath, $fallbackTitle);
    }
}
