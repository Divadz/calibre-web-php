<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;

/** Résultat d'une extraction de métadonnées depuis un fichier uploadé : champs standard + couverture. */
final class ExtractedMetadata
{
    public function __construct(
        public readonly BookMetadata $metadata,
        /** Octets bruts de l'image de couverture extraite, ou null si absente/illisible. */
        public readonly ?string $coverData = null,
    ) {
    }
}
