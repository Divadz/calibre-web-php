<?php

declare(strict_types=1);

namespace App\Conversion;

/**
 * Petit client HTTP découplé pour l'API de conversion distante (CloudConvert, §8.x). Abstraction
 * volontairement minimale : elle permet de tester {@see CloudConvertProvider} avec un double sans
 * réseau, la mise en œuvre réelle étant {@see CurlHttpClient} (ext-curl, seule dépendance HTTP du
 * projet).
 */
interface HttpClient
{
    /**
     * Requête HTTP simple avec corps textuel optionnel (JSON en pratique).
     *
     * @param array<string, string> $headers En-têtes sous la forme nom => valeur.
     * @return array{status: int, body: string}
     */
    public function send(string $method, string $url, ?string $body = null, array $headers = []): array;

    /**
     * Envoi multipart d'un fichier vers un formulaire (task import/upload de CloudConvert).
     *
     * @param array<string, string> $fields Champs du formulaire à envoyer avant le fichier.
     * @return array{status: int, body: string}
     */
    public function upload(string $url, array $fields, string $filePath, string $fileField = 'file'): array;

    /** Télécharge $url dans $destinationPath. Lève {@see ConversionException} en cas d'échec. */
    public function download(string $url, string $destinationPath): void;
}
