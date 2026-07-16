<?php

declare(strict_types=1);

namespace App\I18n;

/**
 * Traducteur minimaliste à repli gracieux (cahier des charges §10, périmètre FR + EN). La clé de
 * traduction EST la chaîne source française : une chaîne absente du catalogue est rendue telle
 * quelle (en français), ce qui permet d'internationaliser les templates progressivement sans jamais
 * afficher de clé technique. Substitution de paramètres via des marqueurs %nom%.
 */
final class Translator
{
    /**
     * @param array<string, string> $catalog Clé (source FR) => traduction ; vide pour la locale « fr ».
     */
    public function __construct(
        private readonly string $locale,
        private readonly array $catalog,
    ) {
    }

    public function locale(): string
    {
        return $this->locale;
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function translate(string $key, array $params = []): string
    {
        $text = $this->catalog[$key] ?? $key;

        foreach ($params as $name => $value) {
            $text = str_replace('%' . $name . '%', (string) $value, $text);
        }

        return $text;
    }
}
