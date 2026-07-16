<?php

declare(strict_types=1);

namespace App\Upload;

use finfo;

/**
 * Valide un fichier uploadé (cahier des charges §5.6) : extension autorisée + type MIME réel via
 * l'extension Fileinfo (équivalent de python-magic), pour ne pas se fier au seul nom de fichier.
 * Périmètre MVP : formats natifs EPUB/FB2/CBZ/CBT.
 */
final class UploadValidator
{
    /**
     * Types MIME acceptés par extension. Une même extension peut correspondre à plusieurs
     * signatures selon la détection (un EPUB est un ZIP, finfo peut renvoyer l'un ou l'autre).
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_MIME = [
        'epub' => ['application/epub+zip', 'application/zip', 'application/octet-stream'],
        'cbz' => ['application/zip', 'application/octet-stream'],
        'cbt' => ['application/x-tar', 'application/tar', 'application/octet-stream'],
        'fb2' => ['text/xml', 'application/xml', 'text/plain', 'text/html', 'application/octet-stream'],
    ];

    public function extension(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }

    /** @return list<string> */
    public function allowedExtensions(): array
    {
        return array_keys(self::ALLOWED_MIME);
    }

    /**
     * Valide un fichier et retourne son extension normalisée, ou un message d'erreur si le format
     * n'est pas accepté (extension inconnue ou signature MIME incohérente).
     *
     * @return array{extension: string, error: string|null}
     */
    public function validate(string $tmpPath, string $originalName): array
    {
        $extension = $this->extension($originalName);

        if (!isset(self::ALLOWED_MIME[$extension])) {
            return ['extension' => $extension, 'error' => "Format non pris en charge : .{$extension}. Formats acceptés : " . implode(', ', $this->allowedExtensions()) . '.'];
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: 'application/octet-stream';
        if (!in_array($mime, self::ALLOWED_MIME[$extension], true)) {
            return ['extension' => $extension, 'error' => "Le contenu du fichier ne correspond pas à un .{$extension} valide (type détecté : {$mime})."];
        }

        return ['extension' => $extension, 'error' => null];
    }
}
