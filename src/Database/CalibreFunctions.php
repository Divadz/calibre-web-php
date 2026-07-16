<?php

declare(strict_types=1);

namespace App\Database;

use Random\RandomException;

/**
 * Implémentations PHP des fonctions SQLite custom que Calibre enregistre normalement côté Python
 * (cahier des charges §4.2). Les triggers de metadata.db (`books_insert_trg`, `books_update_trg`,
 * `series_insert_trg`, `series_update_trg`) appellent `title_sort()` et `uuid4()` ; sans ces
 * fonctions enregistrées sur la connexion PDO, tout INSERT/UPDATE sur `books`/`series` échoue.
 *
 * Enregistrées via {@see Connection::calibre()} au moyen de PDO::sqliteCreateFunction().
 * Méthodes pures et testables unitairement.
 */
final class CalibreFunctions
{
    /**
     * Réplique le `title_sort` par défaut de Calibre : déplace un article de tête en fin de
     * chaîne pour un tri correct ("The Hobbit" → "Hobbit, The"). Calibre n'active par défaut
     * que les articles anglais (A/An/The) tant qu'aucune langue n'est configurée — on reproduit
     * ce comportement à l'identique pour que les valeurs `sort` coïncident avec celles qu'aurait
     * générées Calibre Desktop sur la même bibliothèque.
     */
    public static function titleSort(string $title): string
    {
        $title = trim($title);

        if (preg_match('/^(A|An|The)\s+/i', $title, $matches) === 1) {
            $article = $matches[1];
            $title = trim(substr($title, strlen($matches[0]))) . ', ' . $article;
        }

        return $title;
    }

    /**
     * Réplique l'inversion "Prénom Nom" → "Nom, Prénom" utilisée par Calibre pour `author_sort`
     * (méthode par défaut « invert »). Aucun trigger n'impose cette valeur (Calibre la recalcule
     * lui-même à l'ouverture de la bibliothèque), mais on la renseigne pour un tri cohérent dès
     * l'écriture. Un seul token est laissé tel quel.
     */
    public static function authorSort(string $name): string
    {
        $tokens = preg_split('/\s+/', trim($name)) ?: [];
        $tokens = array_values(array_filter($tokens, static fn (string $t): bool => $t !== ''));

        if (count($tokens) < 2) {
            return trim($name);
        }

        $last = array_pop($tokens);

        return $last . ', ' . implode(' ', $tokens);
    }

    /**
     * UUID version 4 (aléatoire) au format canonique, comme celui que Calibre stocke dans
     * `books.uuid`. Utilisé par le trigger `books_insert_trg`.
     *
     * @throws RandomException
     */
    public static function uuid4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variant RFC 4122

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
