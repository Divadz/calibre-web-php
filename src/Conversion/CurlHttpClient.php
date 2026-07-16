<?php

declare(strict_types=1);

namespace App\Conversion;

use CurlHandle;

/** Mise en œuvre {@see HttpClient} via ext-curl. Frontière impure (réseau). */
final class CurlHttpClient implements HttpClient
{
    public function __construct(
        private readonly int $timeoutSeconds = 120,
    ) {
    }

    public function send(string $method, string $url, ?string $body = null, array $headers = []): array
    {
        $handle = $this->handle($url);
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt($handle, CURLOPT_HTTPHEADER, $this->formatHeaders($headers));

        return $this->execute($handle, $url);
    }

    public function upload(string $url, array $fields, string $filePath, string $fileField = 'file'): array
    {
        if (!is_file($filePath)) {
            throw new ConversionException("Fichier à téléverser introuvable : {$filePath}");
        }

        $handle = $this->handle($url);
        curl_setopt($handle, CURLOPT_POST, true);
        // Le champ fichier doit venir en dernier (exigence des formulaires d'import CloudConvert).
        $payload = $fields;
        $payload[$fileField] = new \CURLFile($filePath, null, basename($filePath));
        curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);

        return $this->execute($handle, $url);
    }

    public function download(string $url, string $destinationPath): void
    {
        $stream = @fopen($destinationPath, 'wb');
        if ($stream === false) {
            throw new ConversionException("Impossible d'écrire le fichier téléchargé : {$destinationPath}");
        }

        $handle = $this->handle($url);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($handle, CURLOPT_FILE, $stream);

        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        fclose($stream);

        if ($ok === false || $status >= 300) {
            @unlink($destinationPath);
            throw new ConversionException("Échec du téléchargement ({$status}) depuis {$url} : {$error}");
        }
    }

    private function handle(string $url): CurlHandle
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new ConversionException('Impossible d\'initialiser curl.');
        }

        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($handle, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 30);

        return $handle;
    }

    /**
     * @return array{status: int, body: string}
     */
    private function execute(CurlHandle $handle, string $url): array
    {
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false) {
            throw new ConversionException("Échec de la requête HTTP vers {$url} : {$error}");
        }

        return ['status' => $status, 'body' => (string) $body];
    }

    /**
     * @param array<string, string> $headers
     * @return list<string>
     */
    private function formatHeaders(array $headers): array
    {
        $formatted = [];
        foreach ($headers as $name => $value) {
            $formatted[] = "{$name}: {$value}";
        }

        return $formatted;
    }
}
