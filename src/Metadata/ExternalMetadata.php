<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Catalog\Identifier;

/**
 * Résultat de recherche de métadonnées auprès d'une source externe (cahier des charges §7.1).
 * Objet valeur brut, indépendant du format de saisie du formulaire (la conversion en valeurs de
 * formulaire est faite par {@see \App\Upload\BookFormValues}).
 */
final class ExternalMetadata
{
    /**
     * @param list<string> $authors
     * @param list<string> $categories
     * @param list<Identifier> $identifiers
     */
    public function __construct(
        public readonly string $title,
        public readonly array $authors = [],
        public readonly ?string $publisher = null,
        public readonly ?string $publishedDate = null,
        public readonly ?string $description = null,
        public readonly array $categories = [],
        public readonly ?string $thumbnailUrl = null,
        public readonly array $identifiers = [],
        public readonly ?string $source = null,
    ) {
    }

    /** Copie en renseignant la source (nom du fournisseur) pour l'affichage des candidats. */
    public function withSource(string $source): self
    {
        return new self(
            $this->title,
            $this->authors,
            $this->publisher,
            $this->publishedDate,
            $this->description,
            $this->categories,
            $this->thumbnailUrl,
            $this->identifiers,
            $source,
        );
    }
}
