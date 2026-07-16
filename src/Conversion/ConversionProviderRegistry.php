<?php

declare(strict_types=1);

namespace App\Conversion;

/**
 * Sélectionne le moteur de conversion adapté à un couple (format source, format cible), avec
 * possibilité d'imposer un moteur précis via son nom (renseigné dans le payload de la tâche). Ne
 * contient que les moteurs réellement configurés : un moteur absent (clé API ou binaire manquant)
 * n'est simplement pas enregistré, et la conversion correspondante devient indisponible.
 */
final class ConversionProviderRegistry
{
    /**
     * @param list<ConversionProvider> $providers
     */
    public function __construct(
        private readonly array $providers,
    ) {
    }

    public function forConversion(string $fromFormat, string $toFormat, ?string $preferredName = null): ?ConversionProvider
    {
        if ($preferredName !== null) {
            foreach ($this->providers as $provider) {
                if ($provider->name() === $preferredName && $provider->supports($fromFormat, $toFormat)) {
                    return $provider;
                }
            }
        }

        foreach ($this->providers as $provider) {
            if ($provider->supports($fromFormat, $toFormat)) {
                return $provider;
            }
        }

        return null;
    }
}
