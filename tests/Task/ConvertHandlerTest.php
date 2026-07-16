<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Catalog\BookMetadata;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CatalogFilter;
use App\Conversion\ConversionProviderRegistry;
use App\Task\Handler\ConvertHandler;
use App\Task\Task;
use App\Task\TaskStatus;
use App\Tests\Support\FakeConversionProvider;
use App\Tests\Support\InMemoryCalibreDatabase;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConvertHandlerTest extends TestCase
{
    private PDO $pdo;

    private string $libraryDir;

    private CalibreWriter $writer;

    private CalibreRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = InMemoryCalibreDatabase::empty(withTriggers: true);
        $this->libraryDir = sys_get_temp_dir() . '/cwphp-conv-' . bin2hex(random_bytes(6));
        mkdir($this->libraryDir, 0775, true);
        $this->writer = new CalibreWriter($this->pdo, $this->libraryDir);
        $this->repository = new CalibreRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->libraryDir);
    }

    #[Test]
    public function convertsAndAddsTheTargetFormat(): void
    {
        $bookId = $this->createEpubBook();
        $provider = new FakeConversionProvider('cloudconvert', [['EPUB', 'AZW3']], 'AZW3-BYTES', '.azw3');
        $handler = $this->handler([$provider]);

        $message = $handler->handle($this->task(['book_id' => $bookId, 'to_format' => 'AZW3', 'provider' => 'cloudconvert']));

        self::assertStringContainsString('AZW3', $message);
        self::assertSame([['EPUB', 'AZW3']], $provider->calls);

        $book = $this->repository->findById($bookId, CatalogFilter::none());
        self::assertNotNull($book);
        self::assertTrue($book->hasFormat('AZW3'));
        $path = $this->libraryDir . '/' . $book->path . '/' . $book->format('AZW3')?->name . '.azw3';
        self::assertFileExists($path);
        self::assertSame('AZW3-BYTES', file_get_contents($path));
    }

    #[Test]
    public function skipsWhenFormatAlreadyPresent(): void
    {
        $bookId = $this->createEpubBook();
        $azw3 = $this->libraryDir . '/pre.azw3';
        file_put_contents($azw3, 'existing');
        $this->writer->addFormat($bookId, $azw3, 'AZW3');

        $provider = new FakeConversionProvider('cloudconvert', [['EPUB', 'AZW3']]);
        $message = $this->handler([$provider])->handle(
            $this->task(['book_id' => $bookId, 'to_format' => 'AZW3']),
        );

        self::assertStringContainsString('existe déjà', $message);
        self::assertSame([], $provider->calls); // aucune conversion déclenchée
    }

    #[Test]
    public function failsWhenNoProviderCanHandleTheConversion(): void
    {
        $bookId = $this->createEpubBook();
        $handler = $this->handler([new FakeConversionProvider('kepubify', [['EPUB', 'KEPUB']])]);

        $this->expectException(RuntimeException::class);
        $handler->handle($this->task(['book_id' => $bookId, 'to_format' => 'AZW3']));
    }

    #[Test]
    public function reportsKindleDeliverySkippedWhenMailerAbsent(): void
    {
        $bookId = $this->createEpubBook();
        $handler = $this->handler([new FakeConversionProvider('cloudconvert', [['EPUB', 'AZW3']], 'x', '.azw3')]);

        $message = $handler->handle($this->task([
            'book_id' => $bookId,
            'to_format' => 'AZW3',
            'deliver_to_kindle' => true,
        ], userId: 7));

        self::assertStringContainsString('Envoi Kindle ignoré', $message);
    }

    /**
     * @param list<\App\Conversion\ConversionProvider> $providers
     */
    private function handler(array $providers): ConvertHandler
    {
        return new ConvertHandler(
            $this->repository,
            $this->writer,
            new ConversionProviderRegistry($providers),
            $this->libraryDir,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function task(array $payload, ?int $userId = null): Task
    {
        return new Task(
            id: 1,
            type: 'convert',
            payload: $payload,
            status: TaskStatus::Running,
            progress: 0,
            message: null,
            userId: $userId,
            createdAt: new DateTimeImmutable(),
            startedAt: new DateTimeImmutable(),
            finishedAt: null,
        );
    }

    private function createEpubBook(): int
    {
        $source = $this->libraryDir . '/src.epub';
        file_put_contents($source, 'epub content');

        return $this->writer->create(
            BookMetadata::create(title: 'The Hobbit', authors: ['J.R.R. Tolkien']),
            $source,
            'EPUB',
        );
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            is_dir($full) ? $this->removeDir($full) : @unlink($full);
        }
        @rmdir($dir);
    }
}
