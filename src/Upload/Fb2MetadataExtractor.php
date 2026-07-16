<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;

/** Extracteur FB2 : lit le fichier et délègue au parseur pur {@see Fb2MetadataParser}. */
final class Fb2MetadataExtractor implements MetadataExtractor
{
    public function __construct(
        private readonly Fb2MetadataParser $parser = new Fb2MetadataParser(),
    ) {
    }

    /** @return list<string> */
    public function supportedExtensions(): array
    {
        return ['fb2'];
    }

    public function extract(string $filePath, string $fallbackTitle): ExtractedMetadata
    {
        $xml = @file_get_contents($filePath);
        if ($xml === false) {
            return new ExtractedMetadata(BookMetadata::create(title: $fallbackTitle));
        }

        return $this->parser->parse($xml, $fallbackTitle);
    }
}
