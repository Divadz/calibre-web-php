<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Rôles en bitmask (cahier des charges §5.2) — conservés tels quels par rapport au projet
 * Python d'origine, un entier combinant plusieurs droits étant plus simple à porter qu'une
 * table de permissions relationnelle.
 */
enum Role: int
{
    case Admin = 1;
    case Download = 2;
    case Upload = 4;
    case Edit = 8;
    case Delete = 16;
    case Passwd = 32;
    case EditShelves = 64;
    case Viewer = 128;
    /** Navigation anonyme — désactivée par défaut (§5.2), gardée disponible en config. */
    case Anonymous = 256;

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administration',
            self::Download => 'Téléchargement',
            self::Upload => 'Upload',
            self::Edit => 'Édition des métadonnées',
            self::Delete => 'Suppression de livres',
            self::Passwd => 'Changement de mot de passe',
            self::EditShelves => 'Édition des étagères publiques',
            self::Viewer => 'Consultation',
            self::Anonymous => 'Navigation anonyme',
        };
    }
}
