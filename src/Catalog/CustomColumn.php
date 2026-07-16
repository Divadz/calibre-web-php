<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * Définition d'une colonne personnalisée Calibre (cahier des charges §4.2). Le schéma des colonnes
 * perso est dynamique : chaque colonne d'id N possède ses propres tables `custom_column_N` (valeurs)
 * et, si elle est normalisée, `books_custom_column_N_link` (liaison livre↔valeur). On ne gère pour
 * l'instant que le motif « texte normalisé multi-valeurs » (identique aux tags), le seul présent en
 * pratique (colonne « étagère ») ; les colonnes composites (calculées par template) sont ignorées.
 *
 * Les noms de tables sont dérivés de l'id entier (jamais d'entrée utilisateur), donc sûrs à
 * interpoler dans les requêtes.
 */
final class CustomColumn
{
    public function __construct(
        public readonly int $id,
        /** Nom machine (unique), ex. « shelf ». */
        public readonly string $label,
        /** Nom affiché, ex. « Etagère ». */
        public readonly string $name,
        public readonly string $datatype,
        public readonly bool $isMultiple,
        public readonly bool $normalized,
    ) {
    }

    public function valueTable(): string
    {
        return 'custom_column_' . $this->id;
    }

    public function linkTable(): string
    {
        return 'books_custom_column_' . $this->id . '_link';
    }

    /** Colonne « étagère » : texte, normalisée, multi-valeurs — gérable comme les tags. */
    public function isNormalizedMultiText(): bool
    {
        return $this->datatype === 'text' && $this->normalized && $this->isMultiple;
    }

    /** Nom du champ de formulaire associé (édition), ex. « cc_5 ». */
    public function formField(): string
    {
        return 'cc_' . $this->id;
    }
}
