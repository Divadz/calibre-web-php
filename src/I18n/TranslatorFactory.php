<?php

declare(strict_types=1);

namespace App\I18n;

/**
 * Construit un {@see Translator} pour une locale en chargeant le catalogue correspondant depuis le
 * répertoire de traductions (`translations/messages.<locale>.php`). La locale « fr » n'a pas de
 * catalogue : les clés sources sont déjà en français (repli direct).
 */
final class TranslatorFactory
{
    public function __construct(
        private readonly string $translationsDirectory,
    ) {
    }

    public function forLocale(string $locale): Translator
    {
        $catalog = [];
        if ($locale !== LocaleResolver::DEFAULT) {
            $file = rtrim($this->translationsDirectory, '/\\') . '/messages.' . $locale . '.php';
            if (is_file($file)) {
                $loaded = require $file;
                if (is_array($loaded)) {
                    /** @var array<string, string> $loaded */
                    $catalog = $loaded;
                }
            }
        }

        return new Translator($locale, $catalog);
    }
}
