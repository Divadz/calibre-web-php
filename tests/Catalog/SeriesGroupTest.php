<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\BookSummary;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Catalog\SeriesGroup;
use App\Tests\Support\InMemoryCalibreDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SeriesGroupTest extends TestCase
{
    /** @param array<string, int>|list<string> $formats formats, ou format => taille */
    private function book(int $id, ?string $series, float $index = 1.0, array $formats = ['CBZ']): BookSummary
    {
        $sizes = array_is_list($formats) ? array_fill_keys($formats, 0) : $formats;

        return new BookSummary($id, "Livre {$id}", [], $series, $series === null ? null : $index, null, false, '', new DateTimeImmutable(), array_keys($sizes), $sizes);
    }

    #[Test]
    public function downloadFormatLabelAndSizeFollowThePreferredFormatOfEachVolume(): void
    {
        $single = new SeriesGroup('Akira', [
            $this->book(1, 'Akira', 1, ['CBZ' => 100, 'PDF' => 900]),
            $this->book(2, 'Akira', 2, ['CBZ' => 50]),
        ]);
        self::assertSame('CBZ', $single->downloadFormatLabel());
        self::assertSame(150, $single->downloadSize());

        $mixed = new SeriesGroup('Akira', [
            $this->book(1, 'Akira', 1, ['CBZ' => 100]),
            $this->book(2, 'Akira', 2, ['AZW3' => 30]),
            $this->book(3, 'Akira', 3, []),
        ]);
        self::assertSame('Divers', $mixed->downloadFormatLabel());
        self::assertSame(['CBZ', 'AZW3'], $mixed->downloadFormats());
        self::assertSame(130, $mixed->downloadSize());

        self::assertNull((new SeriesGroup('Vide', [$this->book(1, 'Vide', 1, [])]))->downloadFormatLabel());
    }

    #[Test]
    public function groupsConsecutiveBooksBySeriesAndPutsBooksWithoutSeriesLast(): void
    {
        $groups = SeriesGroup::group([
            $this->book(1, null),
            $this->book(2, 'Akira', 1),
            $this->book(3, 'Akira', 2),
            $this->book(4, 'Naruto', 1),
            $this->book(5, null),
        ]);

        self::assertSame(['Akira', 'Naruto', null], array_map(static fn ($g) => $g->name, $groups));
        self::assertSame([2, 3], array_map(static fn ($b) => $b->id, $groups[0]->books));
        self::assertSame([1, 5], array_map(static fn ($b) => $b->id, $groups[2]->books));
    }

    #[Test]
    public function preferredFormatFavoursComicFormats(): void
    {
        self::assertSame('CBZ', SeriesGroup::preferredFormat(['PDF', 'EPUB', 'CBZ']));
        self::assertSame('EPUB', SeriesGroup::preferredFormat(['MOBI', 'EPUB']));
        self::assertSame('DJVU', SeriesGroup::preferredFormat(['DJVU']));
        self::assertNull(SeriesGroup::preferredFormat([]));
    }

    #[Test]
    public function downloadUrlsSkipBooksWithoutFiles(): void
    {
        $group = new SeriesGroup('Akira', [$this->book(2, 'Akira', 1, ['CBR', 'CBZ']), $this->book(3, 'Akira', 2, [])]);

        self::assertSame(['/download/2/CBZ'], $group->downloadUrls());
    }

    #[Test]
    public function repositoryListsTaggedBooksOrderedBySeriesThenIndex(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Naruto 2', 'tags' => ['Manga'], 'series' => 'Naruto', 'seriesIndex' => 2]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Akira 10', 'tags' => ['manga'], 'series' => 'Akira', 'seriesIndex' => 10]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Isolé', 'tags' => ['Manga']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Akira 2', 'tags' => ['Manga'], 'series' => 'Akira', 'seriesIndex' => 2]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Roman', 'tags' => ['Roman'], 'series' => 'Akira', 'seriesIndex' => 1]);

        $books = (new CalibreRepository($pdo))->listByTagForSeries('Manga', CatalogFilter::none());

        self::assertSame(['Akira 2', 'Akira 10', 'Naruto 2', 'Isolé'], array_map(static fn ($b) => $b->title, $books));
        self::assertSame(['EPUB'], $books[0]->formats);
        self::assertSame(['EPUB' => 123456], $books[0]->formatSizes);
    }
}
