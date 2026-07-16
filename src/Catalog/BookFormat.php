<?php

declare(strict_types=1);

namespace App\Catalog;

final class BookFormat
{
    public function __construct(
        /** Toujours en majuscules côté Calibre (EPUB, PDF, MOBI...). */
        public readonly string $format,
        public readonly int $uncompressedSize,
        /** Nom de fichier sans extension, tel que stocké par Calibre. */
        public readonly string $name,
    ) {
    }

    /** Chemin relatif au dossier du livre, ex. "Sample Book.epub" (ou ".kepub.epub" pour un KEPUB). */
    public function filename(): string
    {
        return $this->name . FormatExtensions::forFormat($this->format);
    }
}
