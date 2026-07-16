<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * Extension de fichier associée à un format Calibre. La plupart des formats suivent la règle
 * « .<format en minuscules> » (EPUB → .epub, AZW3 → .azw3), mais le KEPUB est stocké et servi
 * avec une double extension `.kepub.epub` : c'est ce que les liseuses Kobo reconnaissent comme
 * un kepub (un simple `.kepub` n'est pas ouvert). Centralisé ici pour que l'écriture (dépôt du
 * fichier converti) et la lecture (nom de téléchargement) restent cohérentes.
 */
final class FormatExtensions
{
    /** Extension avec le point initial, ex. ".epub", ".azw3", ".kepub.epub". */
    public static function forFormat(string $format): string
    {
        return match (strtoupper($format)) {
            'KEPUB' => '.kepub.epub',
            default => '.' . strtolower($format),
        };
    }
}
