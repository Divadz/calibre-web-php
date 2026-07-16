<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\BookMetadata;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CatalogFilter;
use App\Catalog\Identifier;
use App\Tests\Support\InMemoryCalibreDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CalibreWriterTest extends TestCase
{
    private PDO $pdo;

    private string $libraryDir;

    private CalibreWriter $writer;

    private CalibreRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = InMemoryCalibreDatabase::empty(withTriggers: true);
        $this->libraryDir = sys_get_temp_dir() . '/cwphp-test-' . bin2hex(random_bytes(6));
        mkdir($this->libraryDir, 0775, true);
        $this->writer = new CalibreWriter($this->pdo, $this->libraryDir);
        $this->repository = new CalibreRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->libraryDir);
    }

    #[Test]
    public function createInsertsBookWithTriggerGeneratedSortAndUuid(): void
    {
        $bookId = $this->writer->create($this->sampleMeta(), $this->sampleSourceFile(), 'EPUB');

        $row = $this->pdo->query("SELECT * FROM books WHERE id = {$bookId}")->fetch();
        self::assertSame('Hobbit, The', $row['sort']); // title_sort appliqué par le trigger
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $row['uuid']);
        self::assertSame('Tolkien, John Ronald Reuel', $row['author_sort']);
        self::assertStringContainsString("({$bookId})", (string) $row['path']);
    }

    #[Test]
    public function createLinksAllStandardMetadataReadableBackThroughTheRepository(): void
    {
        $meta = BookMetadata::create(
            title: 'The Hobbit',
            authors: ['John Ronald Reuel Tolkien'],
            series: 'Middle-earth',
            seriesIndex: 1.0,
            publisher: 'Allen & Unwin',
            tags: ['Fantasy', 'Classic'],
            languages: ['eng'],
            rating: 8,
            comment: 'There and back again.',
            identifiers: [new Identifier('isbn', '9780261103344')],
        );

        $bookId = $this->writer->create($meta, $this->sampleSourceFile(), 'EPUB');
        $book = $this->repository->findById($bookId, CatalogFilter::none());

        self::assertNotNull($book);
        self::assertSame('The Hobbit', $book->title);
        self::assertSame(['John Ronald Reuel Tolkien'], $book->authorNames());
        self::assertSame('Middle-earth', $book->series?->name);
        self::assertSame('Allen & Unwin', $book->publisher);
        self::assertSame(['Classic', 'Fantasy'], $book->tags); // triés par nom côté repository
        self::assertSame(['eng'], $book->languages);
        self::assertSame(8, $book->rating);
        self::assertSame('There and back again.', $book->comment);
        self::assertSame('isbn', $book->identifiers[0]->type);
        self::assertTrue($book->hasFormat('EPUB'));
    }

    #[Test]
    public function createCopiesTheSourceFileIntoTheLibrary(): void
    {
        $bookId = $this->writer->create($this->sampleMeta(), $this->sampleSourceFile(), 'EPUB');

        $book = $this->repository->findById($bookId, CatalogFilter::none());
        self::assertNotNull($book);
        $expected = $this->libraryDir . '/' . $book->path . '/' . $book->formats[0]->filename();
        self::assertFileExists($expected);
    }

    #[Test]
    public function createWithCoverWritesCoverJpegAndSetsHasCover(): void
    {
        $cover = $this->pngBytes();
        $bookId = $this->writer->create($this->sampleMeta(), $this->sampleSourceFile(), 'EPUB', $cover);

        $book = $this->repository->findById($bookId, CatalogFilter::none());
        self::assertNotNull($book);
        self::assertTrue($book->hasCover);
        self::assertFileExists($this->libraryDir . '/' . $book->path . '/cover.jpg');
    }

    #[Test]
    public function updateMetadataChangesFieldsAndReSortsOnTitleChange(): void
    {
        $bookId = $this->writer->create($this->sampleMeta(), $this->sampleSourceFile(), 'EPUB');

        $this->writer->updateMetadata($bookId, BookMetadata::create(
            title: 'A New Title',
            authors: ['Jane Doe'],
            tags: ['Drama'],
        ));

        $book = $this->repository->findById($bookId, CatalogFilter::none());
        self::assertNotNull($book);
        self::assertSame('A New Title', $book->title);
        self::assertSame(['Jane Doe'], $book->authorNames());
        self::assertSame(['Drama'], $book->tags);

        $sort = $this->pdo->query("SELECT sort FROM books WHERE id = {$bookId}")->fetchColumn();
        self::assertSame('New Title, A', $sort);
    }

    #[Test]
    public function updateMetadataRemovesOrphanedAuthorsButKeepsSharedOnes(): void
    {
        $shared = $this->writer->create(BookMetadata::create('Book One', ['Shared Author', 'Lonely Author']), $this->sampleSourceFile(), 'EPUB');
        $other = $this->writer->create(BookMetadata::create('Book Two', ['Shared Author']), $this->sampleSourceFile(), 'EPUB');
        self::assertNotSame($shared, $other);

        // On retire "Lonely Author" du premier livre : il devient orphelin, "Shared Author" reste utilisé.
        $this->writer->updateMetadata($shared, BookMetadata::create('Book One', ['Shared Author']));

        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM authors WHERE name = 'Lonely Author'")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM authors WHERE name = 'Shared Author'")->fetchColumn());
    }

    #[Test]
    public function deleteRemovesBookCascadesLinksAndDeletesFolder(): void
    {
        $bookId = $this->writer->create($this->sampleMeta(), $this->sampleSourceFile(), 'EPUB');
        $book = $this->repository->findById($bookId, CatalogFilter::none());
        self::assertNotNull($book);
        $bookDir = $this->libraryDir . '/' . $book->path;
        self::assertDirectoryExists($bookDir);

        $this->writer->delete($bookId);

        self::assertNull($this->repository->findById($bookId, CatalogFilter::none()));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM books_authors_link WHERE book = {$bookId}")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM data WHERE book = {$bookId}")->fetchColumn());
        self::assertDirectoryDoesNotExist($bookDir);
    }

    #[Test]
    public function deleteKeepsAuthorStillReferencedByAnotherBook(): void
    {
        $first = $this->writer->create(BookMetadata::create('Book One', ['Frank Herbert']), $this->sampleSourceFile(), 'EPUB');
        $this->writer->create(BookMetadata::create('Book Two', ['Frank Herbert']), $this->sampleSourceFile(), 'EPUB');

        $this->writer->delete($first);

        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM authors WHERE name = 'Frank Herbert'")->fetchColumn());
    }

    private function sampleMeta(): BookMetadata
    {
        return BookMetadata::create(title: 'The Hobbit', authors: ['John Ronald Reuel Tolkien']);
    }

    private function sampleSourceFile(): string
    {
        $path = $this->libraryDir . '/source-' . bin2hex(random_bytes(4)) . '.epub';
        file_put_contents($path, 'fake epub content');

        return $path;
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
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
