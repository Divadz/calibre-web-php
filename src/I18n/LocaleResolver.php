<?php

declare(strict_types=1);

namespace App\I18n;

/**
 * Détermine la langue active parmi les langues supportées (FR + EN, §10), par ordre de priorité :
 * choix explicite (sélecteur/URL), préférence de l'utilisateur, en-tête Accept-Language, défaut FR.
 * Purement fonctionnel (testable) — la lecture de la requête/session est faite par l'appelant.
 */
final class LocaleResolver
{
    public const array SUPPORTED = ['fr', 'en'];
    public const string DEFAULT = 'fr';

    /**
     * @param list<?string> $candidates Codes candidats par priorité décroissante (peuvent être nuls
     *   ou des variantes comme « en-US », « fr,en;q=0.8 »).
     */
    public static function resolve(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            $code = self::normalize($candidate);
            if ($code !== null) {
                return $code;
            }
        }

        return self::DEFAULT;
    }

    private static function normalize(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Prend les 2 premières lettres du premier segment (« en-US » → « en », « fr,en;q=0.8 » → « fr »).
        $first = strtolower(substr(trim(explode(',', $value)[0]), 0, 2));

        return in_array($first, self::SUPPORTED, true) ? $first : null;
    }
}
