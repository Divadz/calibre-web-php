<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;

/**
 * Sortie du parseur OPF : métadonnées + pistes de couverture (hrefs relatifs à l'OPF), essayées
 * en cascade par {@see EpubMetadataExtractor} du plus fiable au plus approximatif.
 */
final class OpfResult
{
    public function __construct(
        public readonly BookMetadata $metadata,
        /** Couverture explicite (meta cover / properties cover-image / id-href "cover"). */
        public readonly ?string $coverHref = null,
        /** Href du premier document du spine — souvent la page de couverture contenant l'image. */
        public readonly ?string $firstSpineHref = null,
        /** Href de la première image du manifeste — dernier repli. */
        public readonly ?string $firstImageHref = null,
    ) {
    }
}
