<?php

declare(strict_types=1);

namespace App\Conversion;

use App\Catalog\FormatExtensions;
use JsonException;

/**
 * Conversion via l'API CloudConvert v2 (cahier des charges §8.x), utilisée pour EPUB → AZW3
 * (Kindle) : le binaire Calibre, seul outil auto-hébergé capable de produire de l'AZW3, ne tient
 * pas dans le quota disque du mutualisé (~600 Mo pour ~1 Go de marge partagée avec la prod).
 *
 * Déroulé d'un « job » CloudConvert : création (import/upload + convert + export/url) → téléversement
 * du fichier vers le formulaire d'import → attente active de la fin du job → téléchargement du
 * résultat. Le transport HTTP est injecté ({@see HttpClient}) pour permettre un test sans réseau.
 */
final class CloudConvertProvider implements ConversionProvider
{
    private const string IMPORT_TASK = 'import-file';
    private const string CONVERT_TASK = 'convert-file';
    private const string EXPORT_TASK = 'export-file';

    /**
     * @param list<string> $targetFormats Formats de sortie autorisés (codes Calibre en majuscules).
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $apiKey,
        private readonly string $temporaryDirectory,
        private readonly string $baseUrl = 'https://api.cloudconvert.com/v2',
        private readonly array $targetFormats = ['AZW3', 'MOBI'],
        private readonly int $maxPollAttempts = 60,
        private readonly int $pollIntervalMicros = 2_000_000,
    ) {
    }

    public function name(): string
    {
        return 'cloudconvert';
    }

    public function supports(string $fromFormat, string $toFormat): bool
    {
        $from = strtoupper($fromFormat);
        $to = strtoupper($toFormat);

        return $from !== '' && $from !== $to && in_array($to, $this->targetFormats, true);
    }

    public function convert(string $sourcePath, string $fromFormat, string $toFormat): string
    {
        if (!$this->supports($fromFormat, $toFormat)) {
            throw new ConversionException("CloudConvert : conversion {$fromFormat} → {$toFormat} non autorisée.");
        }
        if (!is_file($sourcePath)) {
            throw new ConversionException("Fichier source introuvable : {$sourcePath}");
        }

        $job = $this->createJob($fromFormat, $toFormat);
        $jobId = (string) ($job['data']['id'] ?? '');
        if ($jobId === '') {
            throw new ConversionException('CloudConvert : réponse de création sans identifiant de job.');
        }

        $this->uploadSource($job, $sourcePath);
        $exportTask = $this->waitForExport($jobId);

        $fileUrl = $exportTask['result']['files'][0]['url'] ?? null;
        if (!is_string($fileUrl) || $fileUrl === '') {
            throw new ConversionException('CloudConvert : URL du fichier converti absente.');
        }

        $this->ensureDirectory($this->temporaryDirectory);
        $destination = $this->temporaryDirectory . '/' . bin2hex(random_bytes(8)) . FormatExtensions::forFormat($toFormat);
        $this->http->download($fileUrl, $destination);

        return $destination;
    }

    /**
     * @return array<string, mixed>
     */
    private function createJob(string $fromFormat, string $toFormat): array
    {
        try {
            $body = json_encode([
                'tasks' => [
                    self::IMPORT_TASK => ['operation' => 'import/upload'],
                    self::CONVERT_TASK => [
                        'operation' => 'convert',
                        'input' => self::IMPORT_TASK,
                        'input_format' => strtolower($fromFormat),
                        'output_format' => strtolower($toFormat),
                    ],
                    self::EXPORT_TASK => ['operation' => 'export/url', 'input' => self::CONVERT_TASK],
                ],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException('CloudConvert : impossible d\'encoder la requête.', previous: $exception);
        }

        $response = $this->http->send('POST', $this->baseUrl . '/jobs', $body, $this->headers(json: true));
        if ($response['status'] >= 300) {
            throw new ConversionException("CloudConvert : création de job refusée ({$response['status']}) : {$response['body']}");
        }

        return $this->decode($response['body']);
    }

    /**
     * @param array<string, mixed> $job
     */
    private function uploadSource(array $job, string $sourcePath): void
    {
        $form = $this->findTask($job, self::IMPORT_TASK)['result']['form'] ?? null;
        if (!is_array($form) || !isset($form['url']) || !is_string($form['url'])) {
            throw new ConversionException('CloudConvert : formulaire d\'upload absent de la réponse.');
        }

        $parameters = [];
        foreach ((array) ($form['parameters'] ?? []) as $key => $value) {
            $parameters[(string) $key] = (string) $value;
        }

        $upload = $this->http->upload($form['url'], $parameters, $sourcePath, 'file');
        if ($upload['status'] >= 300) {
            throw new ConversionException("CloudConvert : échec du téléversement ({$upload['status']}).");
        }
    }

    /**
     * @return array<string, mixed> La task export-file une fois le job terminé.
     */
    private function waitForExport(string $jobId): array
    {
        for ($attempt = 0; $attempt < $this->maxPollAttempts; $attempt++) {
            $response = $this->http->send('GET', $this->baseUrl . '/jobs/' . $jobId, null, $this->headers(json: false));
            if ($response['status'] >= 300) {
                throw new ConversionException("CloudConvert : consultation du job échouée ({$response['status']}).");
            }

            $job = $this->decode($response['body']);
            $status = (string) ($job['data']['status'] ?? '');

            if ($status === 'error') {
                throw new ConversionException('CloudConvert : la conversion a échoué (' . $this->firstError($job) . ').');
            }
            if ($status === 'finished') {
                return $this->findTask($job, self::EXPORT_TASK);
            }

            if ($this->pollIntervalMicros > 0) {
                usleep($this->pollIntervalMicros);
            }
        }

        throw new ConversionException('CloudConvert : délai dépassé en attendant la fin de la conversion.');
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function findTask(array $job, string $name): array
    {
        foreach ((array) ($job['data']['tasks'] ?? []) as $task) {
            if (is_array($task) && ($task['name'] ?? null) === $name) {
                return $task;
            }
        }

        throw new ConversionException("CloudConvert : tâche « {$name} » absente de la réponse.");
    }

    /**
     * @param array<string, mixed> $job
     */
    private function firstError(array $job): string
    {
        foreach ((array) ($job['data']['tasks'] ?? []) as $task) {
            if (is_array($task) && ($task['status'] ?? null) === 'error' && isset($task['message'])) {
                return (string) $task['message'];
            }
        }

        return 'raison inconnue';
    }

    /**
     * @return array<string, string>
     */
    private function headers(bool $json): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->apiKey];
        if ($json) {
            $headers['Content-Type'] = 'application/json';
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $body): array
    {
        try {
            $decoded = json_decode($body === '' ? '{}' : $body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ConversionException('CloudConvert : réponse JSON illisible.', previous: $exception);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new ConversionException("Impossible de créer le répertoire temporaire : {$directory}");
        }
    }
}
