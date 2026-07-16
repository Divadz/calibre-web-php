<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Conversion\ConversionException;
use App\Conversion\HttpClient;

/**
 * Double d'{@see HttpClient} pour tester {@see \App\Conversion\CloudConvertProvider} sans réseau :
 * on scénarise les réponses de `send()` dans l'ordre des appels, la réponse d'upload et le contenu
 * téléchargé, et on enregistre chaque appel pour l'inspecter dans les assertions.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{status: int, body: string}> */
    private array $sendResponses = [];

    /** @var array{status: int, body: string} */
    private array $uploadResponse = ['status' => 201, 'body' => ''];

    private string $downloadContent = 'converted-bytes';

    /** @var list<array{method: string, url: string, body: ?string, headers: array<string, string>}> */
    public array $sends = [];

    /** @var list<array{url: string, fields: array<string, string>, filePath: string}> */
    public array $uploads = [];

    /** @var list<string> */
    public array $downloads = [];

    /**
     * @param array<string, mixed>|string $body
     */
    public function queueSend(int $status, array|string $body): void
    {
        $this->sendResponses[] = [
            'status' => $status,
            'body' => is_array($body) ? (string) json_encode($body) : $body,
        ];
    }

    public function setUploadResponse(int $status, string $body = ''): void
    {
        $this->uploadResponse = ['status' => $status, 'body' => $body];
    }

    public function setDownloadContent(string $content): void
    {
        $this->downloadContent = $content;
    }

    public function send(string $method, string $url, ?string $body = null, array $headers = []): array
    {
        $this->sends[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers];

        $response = array_shift($this->sendResponses);
        if ($response === null) {
            throw new ConversionException("FakeHttpClient : aucune réponse programmée pour {$method} {$url}");
        }

        return $response;
    }

    public function upload(string $url, array $fields, string $filePath, string $fileField = 'file'): array
    {
        $this->uploads[] = ['url' => $url, 'fields' => $fields, 'filePath' => $filePath];

        return $this->uploadResponse;
    }

    public function download(string $url, string $destinationPath): void
    {
        $this->downloads[] = $url;
        file_put_contents($destinationPath, $this->downloadContent);
    }
}
