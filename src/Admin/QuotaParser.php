<?php

declare(strict_types=1);

namespace App\Admin;

/**
 * Analyse la sortie de la commande `quota -s` pour en extraire l'occupation d'espace du compte
 * (utilisé / limite), afin de surveiller le quota disque du mutualisé — dont le dépassement met le
 * site en erreur (§5.8, incident quota du 2026-07-17). Purement fonctionnel, donc testable sans shell.
 *
 * Exemple de sortie analysée (l'astérisque marque un dépassement) :
 *   Disk quotas for user u40442750 (uid 3498952):
 *        Filesystem   space   quota   limit   grace   files   quota   limit   grace
 *   /dev/mars/infong283
 *                    97597M   108G    108G           35855    263k    263k
 */
final class QuotaParser
{
    public static function parse(string $output): ?QuotaUsage
    {
        // Premier triplet de tailles consécutives = espace utilisé / quota souple / limite dure.
        // (La ligne d'en-tête ne contient aucun chiffre, donc pas de faux positif.)
        // Séparateurs = espaces horizontaux uniquement : le triplet utilisé/quota/limite est sur une
        // seule ligne, et on évite ainsi de capter un chiffre du nom de système de fichiers
        // (ex. « infong283 ») qui précède les valeurs sur la ligne d'avant.
        if (!preg_match(
            '/(\d+(?:[.,]\d+)?)([KMGTP]?)(\*?)[ \t]+(\d+(?:[.,]\d+)?)([KMGTP]?)[ \t]+(\d+(?:[.,]\d+)?)([KMGTP]?)/i',
            $output,
            $m,
        )) {
            return null;
        }

        $used = self::toBytes($m[1], $m[2]);
        $limit = self::toBytes($m[6], $m[7]);
        $overLimit = $m[3] === '*';

        return new QuotaUsage($used, $limit, $overLimit);
    }

    private static function toBytes(string $number, string $unit): int
    {
        $value = (float) str_replace(',', '.', $number);
        $factor = match (strtoupper($unit)) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            'T' => 1024 ** 4,
            'P' => 1024 ** 5,
            default => 1,
        };

        return (int) round($value * $factor);
    }
}
