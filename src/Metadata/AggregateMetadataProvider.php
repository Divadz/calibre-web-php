<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Agrège plusieurs {@see MetadataProvider} (cahier des charges §7.1) : la recherche interroge TOUTES
 * les sources et concatène leurs candidats, chacun étiqueté par sa provenance ({@see
 * ExternalMetadata::withSource()}). Adapté à une bibliothèque hétérogène (mangas + livres FR) où
 * chaque source excelle sur un domaine différent : l'utilisateur voit tous les candidats et choisit.
 * Aucune exception ne remonte (les fournisseurs renvoient une liste vide en cas d'indisponibilité).
 */
final class AggregateMetadataProvider implements MetadataProvider
{
    /** @var list<MetadataProvider> */
    private readonly array $providers;

    public function __construct(MetadataProvider ...$providers)
    {
        $this->providers = array_values($providers);
    }

    public function name(): string
    {
        $names = array_map(static fn (MetadataProvider $p): string => $p->name(), $this->providers);

        return $names === [] ? 'aucune' : implode(' + ', $names);
    }

    public function search(string $query, int $limit = 5): array
    {
        $count = count($this->providers);
        if ($count === 0) {
            return [];
        }

        // Répartit l'enveloppe de résultats entre les sources (au moins 3 candidats par source).
        $perProvider = max(3, (int) ceil($limit / $count));

        $results = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->search($query, $perProvider) as $meta) {
                $results[] = $meta->withSource($provider->name());
            }
        }

        return $results;
    }
}
