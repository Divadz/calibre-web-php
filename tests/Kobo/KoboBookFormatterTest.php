<?php

declare(strict_types=1);

namespace App\Tests\Kobo;

use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Kobo\KoboBookFormatter;
use App\Tests\Support\InMemoryCalibreDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KoboBookFormatterTest extends TestCase
{
    private function book(array $extra = [])
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $id = InMemoryCalibreDatabase::insertBook($pdo, $extra);

        return (new CalibreRepository($pdo))->findById($id, CatalogFilter::none());
    }

    private function formatter(): KoboBookFormatter
    {
        return new KoboBookFormatter('https://books.example.test', 'the-token');
    }

    #[Test]
    public function metadataUsesTheBookUuidAsId(): void
    {
        $book = $this->book(['title' => 'Dune']);

        $metadata = $this->formatter()->metadata($book);

        self::assertSame($book->uuid, $metadata['Id']);
        self::assertSame($book->uuid, $metadata['RevisionId']);
        self::assertSame($book->uuid, $metadata['EntitlementId']);
        self::assertSame('Dune', $metadata['Title']);
    }

    #[Test]
    public function metadataJoinsAuthorNamesIntoAttribution(): void
    {
        $book = $this->book(['authors' => ['Alice', 'Bob']]);

        $metadata = $this->formatter()->metadata($book);

        self::assertSame('Alice, Bob', $metadata['Attribution']);
        self::assertSame(['Alice', 'Bob'], $metadata['Contributors']);
    }

    #[Test]
    public function metadataOmitsSeriesWhenTheBookHasNone(): void
    {
        $book = $this->book(['title' => 'Standalone']);

        self::assertNull($this->formatter()->metadata($book)['Series']);
    }

    #[Test]
    public function metadataIncludesSeriesWhenPresent(): void
    {
        $book = $this->book(['series' => 'The Series', 'seriesIndex' => 2.5]);

        $series = $this->formatter()->metadata($book)['Series'];

        self::assertSame('The Series', $series['Name']);
        self::assertSame(2.5, $series['Number']);
    }

    #[Test]
    public function downloadUrlsPointToTheKoboNamespacedRouteWithTheToken(): void
    {
        $book = $this->book(['formats' => ['epub']]);

        $downloadUrls = $this->formatter()->metadata($book)['DownloadUrls'];

        self::assertCount(1, $downloadUrls);
        self::assertSame(
            "https://books.example.test/kobo/the-token/v1/books/{$book->uuid}/download/EPUB",
            $downloadUrls[0]['Url'],
        );
        self::assertSame('EPUB', $downloadUrls[0]['Format']);
    }

    #[Test]
    public function entitlementWrapsBookEntitlementAndMetadata(): void
    {
        $book = $this->book(['title' => 'Wrapped']);

        $entitlement = $this->formatter()->entitlement($book);

        self::assertSame($book->uuid, $entitlement['BookEntitlement']['Id']);
        self::assertFalse($entitlement['BookEntitlement']['IsRemoved']);
        self::assertSame('Wrapped', $entitlement['BookMetadata']['Title']);
    }
}
