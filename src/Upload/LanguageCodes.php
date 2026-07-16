<?php

declare(strict_types=1);

namespace App\Upload;

/**
 * Normalise les codes langue vers l'ISO 639-2 utilisé par Calibre (ex. "fra", "eng"). Les fichiers
 * EPUB/FB2 utilisent souvent l'ISO 639-1 à deux lettres ("fr", "en") — on les convertit pour rester
 * cohérent avec le format de stockage de metadata.db. Table volontairement limitée aux langues
 * courantes ; tout code inconnu est repassé tel quel (en minuscules).
 */
final class LanguageCodes
{
    /** @var array<string, string> ISO 639-1 → ISO 639-2 (variante utilisée par Calibre). */
    private const MAP = [
        'en' => 'eng', 'fr' => 'fra', 'de' => 'deu', 'es' => 'spa', 'it' => 'ita',
        'pt' => 'por', 'nl' => 'nld', 'ru' => 'rus', 'ja' => 'jpn', 'zh' => 'zho',
        'ar' => 'ara', 'pl' => 'pol', 'sv' => 'swe', 'da' => 'dan', 'no' => 'nor',
        'fi' => 'fin', 'cs' => 'ces', 'el' => 'ell', 'tr' => 'tur', 'ko' => 'kor',
        'la' => 'lat', 'he' => 'heb', 'hu' => 'hun', 'ro' => 'ron', 'uk' => 'ukr',
        'ca' => 'cat', 'hi' => 'hin', 'id' => 'ind', 'th' => 'tha', 'vi' => 'vie',
    ];

    public static function toIso6392(string $code): string
    {
        // "fr-FR" / "en_US" → on ne garde que la partie principale.
        $code = strtolower(trim($code));
        $code = (string) preg_replace('/[-_].*$/', '', $code);

        return self::MAP[$code] ?? $code;
    }
}
