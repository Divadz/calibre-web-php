<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CatalogFilter;
use App\Catalog\CustomColumnRepository;
use App\Tests\Support\InMemoryCalibreDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CustomColumnTest extends TestCase
{
    private PDO $pdo;

    private CustomColumnRepository $columns;

    private CalibreWriter $writer;

    private CalibreRepository $books;

    protected function setUp(): void
    {
        $this->pdo = InMemoryCalibreDatabase::empty(withTriggers: true, withCustomColumns: true);
        $this->columns = new CustomColumnRepository($this->pdo);
        $this->writer = new CalibreWriter($this->pdo, sys_get_temp_dir());
        $this->books = new CalibreRepository($this->pdo);
    }

    #[Test]
    public function discoversTheShelfColumnAsNormalizedMultiText(): void
    {
        $supported = $this->columns->supportedColumns();

        self::assertCount(1, $supported);
        self::assertSame(5, $supported[0]->id);
        self::assertSame('shelf', $supported[0]->label);
        self::assertSame('Etagère', $supported[0]->name);
        self::assertTrue($supported[0]->isNormalizedMultiText());
    }

    #[Test]
    public function discoverIsEmptyWhenLibraryHasNoCustomColumns(): void
    {
        $plain = new CustomColumnRepository(InMemoryCalibreDatabase::empty());

        self::assertSame([], $plain->discover());
        self::assertSame([], $plain->supportedColumns());
    }

    #[Test]
    public function syncCreatesValuesAndLinksDeduplicatingCaseInsensitively(): void
    {
        $bookId = InMemoryCalibreDatabase::insertBook($this->pdo);
        $column = $this->columns->supportedColumns()[0];

        $this->writer->syncCustomColumnValues($column, $bookId, ['Feist', 'Manga - Pluto', 'feist', '  ']);

        self::assertSame(['Feist', 'Manga - Pluto'], $this->columns->valuesForBook($column, $bookId));
    }

    #[Test]
    public function reSyncRemovesLinksAndCleansOrphanValues(): void
    {
        $bookId = InMemoryCalibreDatabase::insertBook($this->pdo);
        $column = $this->columns->supportedColumns()[0];

        $this->writer->syncCustomColumnValues($column, $bookId, ['Feist', 'Manga - Pluto']);
        $this->writer->syncCustomColumnValues($column, $bookId, ['Manga - Pluto']);

        self::assertSame(['Manga - Pluto'], $this->columns->valuesForBook($column, $bookId));
        // « Feist » n'est plus lié à aucun livre → valeur supprimée.
        $remaining = array_column($this->columns->distinctValues($column), 'value');
        self::assertNotContains('Feist', $remaining);
        self::assertContains('Manga - Pluto', $remaining);
    }

    #[Test]
    public function sharedValueSurvivesWhenStillLinkedByAnotherBook(): void
    {
        $first = InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'Un']);
        $second = InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'Deux']);
        $column = $this->columns->supportedColumns()[0];

        $this->writer->syncCustomColumnValues($column, $first, ['H2G2']);
        $this->writer->syncCustomColumnValues($column, $second, ['H2G2']);
        $this->writer->syncCustomColumnValues($column, $first, []); // retire H2G2 du premier

        self::assertContains('H2G2', array_column($this->columns->distinctValues($column), 'value'));
        self::assertSame(['H2G2'], $this->columns->valuesForBook($column, $second));
    }

    #[Test]
    public function distinctValuesReportsCounts(): void
    {
        $a = InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'A']);
        $b = InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'B']);
        $column = $this->columns->supportedColumns()[0];
        $this->writer->syncCustomColumnValues($column, $a, ['H2G2', 'Feist']);
        $this->writer->syncCustomColumnValues($column, $b, ['H2G2']);

        $byValue = [];
        foreach ($this->columns->distinctValues($column) as $row) {
            $byValue[$row['value']] = $row['count'];
        }

        self::assertSame(2, $byValue['H2G2']);
        self::assertSame(1, $byValue['Feist']);
    }

    #[Test]
    public function listsBooksByShelfValueRespectingCount(): void
    {
        $a = InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'A']);
        $b = InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'B']);
        InMemoryCalibreDatabase::insertBook($this->pdo, ['title' => 'C']);
        $column = $this->columns->supportedColumns()[0];
        $this->writer->syncCustomColumnValues($column, $a, ['H2G2']);
        $this->writer->syncCustomColumnValues($column, $b, ['H2G2']);

        $filter = CatalogFilter::none();
        self::assertSame(2, $this->books->countByCustomValue(5, 'H2G2', $filter));

        $summaries = $this->books->listByCustomValue(5, 'H2G2', 10, 0, $filter);
        $titles = array_map(static fn ($s): string => $s->title, $summaries);
        sort($titles);
        self::assertSame(['A', 'B'], $titles);
    }
}
