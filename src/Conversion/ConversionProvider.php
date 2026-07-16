<?php

declare(strict_types=1);

namespace App\Conversion;

/**
 * Moteur de conversion d'un format ebook vers un autre (cahier des charges §8.x). Deux mises en
 * œuvre : {@see KepubifyProvider} (EPUB → KEPUB, auto-hébergé) et {@see CloudConvertProvider}
 * (EPUB → AZW3 via API, le binaire Calibre ne tenant pas dans le quota du mutualisé).
 */
interface ConversionProvider
{
    /** Identifiant stable, utilisé dans le payload de tâche pour cibler un moteur précis. */
    public function name(): string;

    /** Ce moteur sait-il convertir $fromFormat vers $toFormat (codes format Calibre, insensibles à la casse) ? */
    public function supports(string $fromFormat, string $toFormat): bool;

    /**
     * Convertit $sourcePath (au format $fromFormat) vers $toFormat et retourne le chemin d'un
     * fichier temporaire contenant le résultat. À l'appelant de supprimer ce fichier après usage.
     * Lève {@see ConversionException} en cas d'échec.
     */
    public function convert(string $sourcePath, string $fromFormat, string $toFormat): string;
}
