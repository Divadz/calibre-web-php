<?php

declare(strict_types=1);

namespace App\Upload;

/**
 * Extrait les métadonnées standard et la couverture d'un fichier livre (cahier des charges §6).
 * Chaque implémentation gère un ou plusieurs formats. L'extraction est « best-effort » : les
 * champs absents restent nuls/vides, le titre repli étant le nom de fichier fourni.
 */
interface MetadataExtractor
{
    /** @return list<string> Extensions gérées, en minuscules et sans point (ex. ['epub']). */
    public function supportedExtensions(): array;

    public function extract(string $filePath, string $fallbackTitle): ExtractedMetadata;
}
