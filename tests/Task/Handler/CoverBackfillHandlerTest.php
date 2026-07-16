<?php

declare(strict_types=1);

namespace App\Tests\Task\Handler;

use App\Catalog\BookMetadata;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CoverService;
use App\Task\Handler\CoverBackfillHandler;
use App\Task\Task;
use App\Task\TaskStatus;
use App\Tests\Support\InMemoryCalibreDatabase;
use App\Upload\MetadataExtractorRegistry;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class CoverBackfillHandlerTest extends TestCase
{
    private PDO $pdo;

    private string $libraryDir;

    protected function setUp(): void
    {
        $this->pdo = InMemoryCalibreDatabase::empty(withTriggers: true);
        $this->libraryDir = sys_get_temp_dir() . '/cwphp-bf-' . bin2hex(random_bytes(6));
        mkdir($this->libraryDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->libraryDir);
    }

    #[Test]
    public function extractsAndStoresCoversForBooksThatLackThem(): void
    {
        $writer = new CalibreWriter($this->pdo, $this->libraryDir);
        $books = new CalibreRepository($this->pdo);

        // Livre créé sans couverture, mais dont le fichier EPUB en contient une.
        $bookId = $writer->create(BookMetadata::create('Sans Couverture', ['Auteur']), $this->buildEpubWithCover(), 'EPUB');
        self::assertSame(0, (int) $this->pdo->query("SELECT has_cover FROM books WHERE id = {$bookId}")->fetchColumn());

        $covers = new CoverService($this->libraryDir, $this->libraryDir . '/_cache', $this->libraryDir . '/placeholder.jpg');
        $handler = new CoverBackfillHandler($books, MetadataExtractorRegistry::default(), $covers, $writer, $this->libraryDir);

        $message = $handler->handle($this->task());

        self::assertSame(1, (int) $this->pdo->query("SELECT has_cover FROM books WHERE id = {$bookId}")->fetchColumn());
        $path = $books->findById($bookId, \App\Catalog\CatalogFilter::none())?->path;
        self::assertFileExists($this->libraryDir . '/' . $path . '/cover.jpg');
        self::assertStringContainsString('1 sur 1', $message);
    }

    private function buildEpubWithCover(): string
    {
        $source = $this->libraryDir . '/source-' . bin2hex(random_bytes(4)) . '.epub';
        $zip = new ZipArchive();
        $zip->open($source, ZipArchive::CREATE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container xmlns="urn:oasis:names:tc:opendocument:xmlns:container" version="1.0"><rootfiles><rootfile full-path="content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $zip->addFromString('content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="2.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Sans Couverture</dc:title><meta name="cover" content="cov"/></metadata><manifest><item id="cov" href="cover.jpg" media-type="image/jpeg"/></manifest></package>');
        $zip->addFromString('cover.jpg', $this->jpegBytes());
        $zip->close();

        return $source;
    }

    private function jpegBytes(): string
    {
        $image = imagecreatetruecolor(20, 30);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function task(): Task
    {
        return new Task(1, 'cover-backfill', [], TaskStatus::Running, 0, null, null, new DateTimeImmutable(), null, null);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            is_dir($full) ? $this->rrmdir($full) : @unlink($full);
        }
        @rmdir($dir);
    }
}
