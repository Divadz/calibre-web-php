<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Source de métadonnées externes interrogeable (cahier des charges §7.1). Mise en œuvre actuelle :
 * {@see GoogleBooksProvider}. L'interface permet d'en ajouter d'autres (BnF, Open Library…) sans
 * toucher au contrôleur.
 */
interface MetadataProvider
{
    public function name(): string;

    /**
     * Recherche libre (titre, auteur, ISBN…). Retourne au plus $limit candidats, liste vide en
     * l'absence de résultat ou en cas d'indisponibilité de la source (jamais d'exception fatale
     * pour une simple recherche facultative).
     *
     * @return list<ExternalMetadata>
     */
    public function search(string $query, int $limit = 5): array;
}
