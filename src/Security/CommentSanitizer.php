<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Assainit le HTML des commentaires/résumés Calibre avant affichage (cahier des charges §6.7).
 *
 * Le champ `comments` de metadata.db contient du HTML arbitraire (saisi dans Calibre Desktop ou
 * importé de sources tierces) : l'afficher en `|raw` sans filtrage est une faille XSS (le projet
 * Python d'origine a d'ailleurs eu un correctif dédié). On s'appuie sur symfony/html-sanitizer
 * (basé sur la spec W3C Sanitizer, bien plus léger que HTMLPurifier) avec un jeu d'éléments sûrs :
 * mise en forme, listes, titres, liens (schémas http/https/mailto), tableaux ; scripts, styles,
 * iframes, gestionnaires d'événements et schémas dangereux (javascript:) sont supprimés.
 *
 * On assainit à l'AFFICHAGE, jamais au stockage : le HTML original reste intact en base pour
 * préserver la compatibilité bidirectionnelle avec Calibre Desktop.
 */
final class CommentSanitizer
{
    private readonly HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowRelativeLinks()
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->withMaxInputLength(500_000);

        $this->sanitizer = new HtmlSanitizer($config);
    }

    /** HTML sûr, prêt à être rendu tel quel (chaîne vide si l'entrée est vide). */
    public function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return $this->sanitizer->sanitize($html);
    }

    /**
     * Version texte brut (balises retirées, entités décodées, espaces normalisés) pour les contextes
     * non-HTML comme la description JSON envoyée aux liseuses Kobo (§7.3).
     */
    public function toPlainText(?string $html): string
    {
        if ($html === null) {
            return '';
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
