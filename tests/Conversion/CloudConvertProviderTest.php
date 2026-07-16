<?php

declare(strict_types=1);

namespace App\Tests\Conversion;

use App\Conversion\CloudConvertProvider;
use App\Conversion\ConversionException;
use App\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CloudConvertProviderTest extends TestCase
{
    private string $tempDir;

    private string $sourceFile;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/cwphp-cc-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
        $this->sourceFile = $this->tempDir . '/source.epub';
        file_put_contents($this->sourceFile, 'epub bytes');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    #[Test]
    public function supportsOnlyConfiguredTargetFormats(): void
    {
        $provider = $this->provider(new FakeHttpClient());

        self::assertTrue($provider->supports('EPUB', 'AZW3'));
        self::assertTrue($provider->supports('EPUB', 'MOBI'));
        self::assertFalse($provider->supports('EPUB', 'KEPUB'));
        self::assertFalse($provider->supports('AZW3', 'AZW3'));
    }

    #[Test]
    public function convertRunsTheFullJobFlowAndDownloadsResult(): void
    {
        $http = new FakeHttpClient();
        // 1) création du job : renvoie l'id + le formulaire d'upload de la task import.
        $http->queueSend(201, [
            'data' => [
                'id' => 'job-123',
                'tasks' => [
                    ['name' => 'import-file', 'operation' => 'import/upload', 'result' => [
                        'form' => ['url' => 'https://upload.example/target', 'parameters' => ['key' => 'v']],
                    ]],
                    ['name' => 'convert-file', 'operation' => 'convert'],
                    ['name' => 'export-file', 'operation' => 'export/url'],
                ],
            ],
        ]);
        // 2) premier poll : encore en cours.
        $http->queueSend(200, ['data' => ['id' => 'job-123', 'status' => 'processing', 'tasks' => []]]);
        // 3) second poll : terminé, la task export porte le fichier résultat.
        $http->queueSend(200, ['data' => [
            'id' => 'job-123',
            'status' => 'finished',
            'tasks' => [
                ['name' => 'export-file', 'status' => 'finished', 'result' => [
                    'files' => [['filename' => 'book.azw3', 'url' => 'https://files.example/book.azw3']],
                ]],
            ],
        ]]);
        $http->setDownloadContent('AZW3-RESULT');

        $result = $this->provider($http)->convert($this->sourceFile, 'EPUB', 'AZW3');

        self::assertFileExists($result);
        self::assertSame('AZW3-RESULT', file_get_contents($result));
        self::assertStringEndsWith('.azw3', $result);

        // Le job demande bien une sortie azw3 depuis un epub.
        self::assertStringContainsString('"output_format":"azw3"', (string) $http->sends[0]['body']);
        self::assertStringContainsString('"input_format":"epub"', (string) $http->sends[0]['body']);
        // Le fichier source a été téléversé vers l'URL du formulaire d'import.
        self::assertSame('https://upload.example/target', $http->uploads[0]['url']);
        self::assertSame($this->sourceFile, $http->uploads[0]['filePath']);
        self::assertSame(['https://files.example/book.azw3'], $http->downloads);
        // En-tête d'authentification Bearer présent.
        self::assertSame('Bearer test-key', $http->sends[0]['headers']['Authorization']);
    }

    #[Test]
    public function convertThrowsWhenJobReportsError(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(201, [
            'data' => [
                'id' => 'job-err',
                'tasks' => [
                    ['name' => 'import-file', 'result' => ['form' => ['url' => 'https://up', 'parameters' => []]]],
                ],
            ],
        ]);
        $http->queueSend(200, ['data' => [
            'status' => 'error',
            'tasks' => [['name' => 'convert-file', 'status' => 'error', 'message' => 'format non supporté']],
        ]]);

        $this->expectException(ConversionException::class);
        $this->expectExceptionMessageMatches('/format non support/');
        $this->provider($http)->convert($this->sourceFile, 'EPUB', 'AZW3');
    }

    #[Test]
    public function convertThrowsWhenJobCreationRefused(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(401, ['message' => 'Unauthenticated']);

        $this->expectException(ConversionException::class);
        $this->provider($http)->convert($this->sourceFile, 'EPUB', 'AZW3');
    }

    private function provider(FakeHttpClient $http): CloudConvertProvider
    {
        return new CloudConvertProvider(
            $http,
            'test-key',
            $this->tempDir,
            'https://api.test/v2',
            ['AZW3', 'MOBI'],
            maxPollAttempts: 5,
            pollIntervalMicros: 0,
        );
    }
}
