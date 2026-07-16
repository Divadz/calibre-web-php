<?php

declare(strict_types=1);

namespace App\Upload;

use DOMDocument;

/**
 * Chargement XML durci contre les attaques XXE (cahier des charges §6.1). On charge avec LIBXML_NONET
 * (pas d'accès réseau) et sans LIBXML_NOENT (pas d'expansion d'entités) — depuis libxml 2.9, le
 * chargement d'entités externes est désactivé par défaut, ces garde-fous le verrouillent explicitement.
 */
final class Xml
{
    public static function load(string $xml): ?DOMDocument
    {
        if (trim($xml) === '') {
            return null;
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }
}
