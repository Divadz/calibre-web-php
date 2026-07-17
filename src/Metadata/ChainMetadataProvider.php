<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Compose plusieurs {@see MetadataProvider} par ordre de priorité (cahier des charges §7.1) : la
 * recherche interroge chaque source successivement et retourne les premiers résultats non vides.
 * Permet la stratégie « Google Books en priorité si une clé API est configurée, Open Library en repli
 * fiable sinon » sans complexifier le contrôleur. Aucune exception ne remonte : une source
 * indisponible est simplement ignorée (les fournisseurs renvoient une liste vide).
 */
final class ChainMetadataProvider implements MetadataProvider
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
        foreach ($this->providers as $provider) {
            $results = $provider->search($query, $limit);
            if ($results !== []) {
                return $results;
            }
        }

        return [];
    }
}
