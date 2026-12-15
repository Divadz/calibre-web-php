<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Auth\RoleSet;
use App\Auth\User;
use App\Catalog\BookOrder;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Tests\Support\InMemoryCalibreDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CalibreRepositoryTest extends TestCase
{
    private function user(array $allowedTags = [], array $deniedTags = []): User
    {
        return new User(1, 'u', null, 'hash', RoleSet::none(), $allowedTags, $deniedTags, 'fr');
    }

    #[Test]
    public function listRecentOrdersByTimestampDescending(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Oldest', 'timestamp' => '2020-01-01 00:00:00']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Newest', 'timestamp' => '2024-01-01 00:00:00']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Middle', 'timestamp' => '2022-01-01 00:00:00']);

        $titles = array_map(
            static fn ($b) => $b->title,
            (new CalibreRepository($pdo))->listRecent(10, 0, CatalogFilter::none()),
        );

        self::assertSame(['Newest', 'Middle', 'Oldest'], $titles);
    }

    #[Test]
    public function listRecentRespectsLimitAndOffset(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        for ($i = 1; $i <= 5; $i++) {
            InMemoryCalibreDatabase::insertBook($pdo, ['title' => "Book {$i}", 'timestamp' => "2024-01-0{$i} 00:00:00"]);
        }

        $repository = new CalibreRepository($pdo);
        $page = $repository->listRecent(2, 2, CatalogFilter::none());

        self::assertCount(2, $page);
        self::assertSame(['Book 3', 'Book 2'], array_map(static fn ($b) => $b->title, $page));
    }

    #[Test]
    public function listBooksOrdersByAuthorThenSeriesThenVolume(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $add = static function (string $title, string $authorSort, array $extra = []) use ($pdo): void {
            $id = InMemoryCalibreDatabase::insertBook($pdo, ['title' => $title] + $extra);
            $pdo->prepare('UPDATE books SET author_sort = ? WHERE id = ?')->execute([$authorSort, $id]);
        };
        $add('Zorro', 'Zola, Émile');
        $add('Tome 2', 'Oda, Eiichiro', ['series' => 'One Piece', 'seriesIndex' => 2.0]);
        $add('Hors série', 'Oda, Eiichiro');
        $add('Tome 1', 'Oda, Eiichiro', ['series' => 'One Piece', 'seriesIndex' => 1.0]);
        $add('Anonyme', '');
        $add('Akira 1', 'Otomo, Katsuhiro', ['series' => 'Akira', 'seriesIndex' => 1.0]);

        $titles = array_map(
            static fn ($b) => $b->title,
            (new CalibreRepository($pdo))->listBooks(10, 0, CatalogFilter::none(), BookOrder::AuthorSeries),
        );

        // Oda : « Hors série » (titre H) avant la série « One Piece » (O), tomes dans l'ordre ; sans auteur en dernier.
        self::assertSame(['Hors série', 'Tome 1', 'Tome 2', 'Akira 1', 'Zorro', 'Anonyme'], $titles);
    }

    #[Test]
    public function listRecentAggregatesMultipleAuthors(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Collab', 'authors' => ['Alice', 'Bob']]);

        $book = (new CalibreRepository($pdo))->listRecent(10, 0, CatalogFilter::none())[0];

        self::assertEqualsCanonicalizing(['Alice', 'Bob'], $book->authorNames);
    }

    #[Test]
    public function countVisibleCountsAllBooksWithoutFilter(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'A']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'B']);

        self::assertSame(2, (new CalibreRepository($pdo))->countVisible(CatalogFilter::none()));
    }

    #[Test]
    public function aDeniedTagExcludesTheBookFromListingAndCount(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Visible', 'tags' => ['Jeunesse']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Hidden', 'tags' => ['Adulte']]);

        $repository = new CalibreRepository($pdo);
        $filter = CatalogFilter::forUser($this->user(deniedTags: ['Adulte']));

        self::assertSame(1, $repository->countVisible($filter));
        self::assertSame(['Visible'], array_map(static fn ($b) => $b->title, $repository->listRecent(10, 0, $filter)));
    }

    #[Test]
    public function anAllowlistOnlyShowsBooksWithAMatchingTag(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Kids book', 'tags' => ['Jeunesse']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Other book', 'tags' => ['Policier']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Untagged book']);

        $filter = CatalogFilter::forUser($this->user(allowedTags: ['Jeunesse']));

        $titles = array_map(
            static fn ($b) => $b->title,
            (new CalibreRepository($pdo))->listRecent(10, 0, $filter),
        );

        self::assertSame(['Kids book'], $titles);
    }

    #[Test]
    public function searchMatchesByTitleAuthorSeriesAndTag(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Dune']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Other', 'authors' => ['Dune Herbert']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Third', 'series' => 'Duneworld']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Fourth', 'tags' => ['Dune-esque']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Unrelated']);

        $repository = new CalibreRepository($pdo);
        $results = $repository->search('dune', 10, 0, CatalogFilter::none());

        self::assertCount(4, $results);
        self::assertSame(4, $repository->countSearch('dune', CatalogFilter::none()));
    }

    #[Test]
    public function searchRespectsTheCatalogFilter(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Dune Adulte', 'tags' => ['Adulte']]);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Dune Jeunesse']);

        $filter = CatalogFilter::forUser($this->user(deniedTags: ['Adulte']));
        $results = (new CalibreRepository($pdo))->search('dune', 10, 0, $filter);

        self::assertSame(['Dune Jeunesse'], array_map(static fn ($b) => $b->title, $results));
    }

    #[Test]
    public function findByIdReturnsAFullyHydratedBook(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $id = InMemoryCalibreDatabase::insertBook($pdo, [
            'title' => 'Complete Book',
            'authors' => ['Alice', 'Bob'],
            'tags' => ['Jeunesse', 'BD'],
            'series' => 'The Series',
            'seriesIndex' => 2.5,
            'rating' => 8,
            'comment' => 'A great book.',
            'formats' => ['epub', 'pdf'],
        ]);

        $book = (new CalibreRepository($pdo))->findById($id, CatalogFilter::none());

        self::assertNotNull($book);
        self::assertSame('Complete Book', $book->title);
        self::assertEqualsCanonicalizing(['Alice', 'Bob'], $book->authorNames());
        self::assertEqualsCanonicalizing(['Jeunesse', 'BD'], $book->tags);
        self::assertSame('The Series', $book->series->name);
        self::assertSame(2.5, $book->seriesIndex);
        self::assertSame(8, $book->rating);
        self::assertSame('A great book.', $book->comment);
        self::assertTrue($book->hasFormat('EPUB'));
        self::assertTrue($book->hasFormat('pdf'));
        self::assertFalse($book->hasFormat('MOBI'));
    }

    #[Test]
    public function findByIdReturnsNullForAnUnknownId(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();

        self::assertNull((new CalibreRepository($pdo))->findById(999, CatalogFilter::none()));
    }

    #[Test]
    public function findByIdReturnsNullWhenFilteredOutEvenIfTheBookExists(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $id = InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Secret', 'tags' => ['Adulte']]);

        $filter = CatalogFilter::forUser($this->user(deniedTags: ['Adulte']));

        self::assertNull((new CalibreRepository($pdo))->findById($id, $filter));
    }

    #[Test]
    public function bookFormatBuildsTheExpectedFilename(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $id = InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'My Book', 'formats' => ['epub']]);

        $book = (new CalibreRepository($pdo))->findById($id, CatalogFilter::none());

        self::assertSame('My Book.epub', $book->format('EPUB')->filename());
    }

    #[Test]
    public function findByUuidReturnsTheMatchingBook(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $id = InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Findable']);
        $uuid = (string) $pdo->query("SELECT uuid FROM books WHERE id = {$id}")->fetchColumn();

        $book = (new CalibreRepository($pdo))->findByUuid($uuid, CatalogFilter::none());

        self::assertNotNull($book);
        self::assertSame('Findable', $book->title);
    }

    #[Test]
    public function findByUuidReturnsNullForAnUnknownUuid(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();

        self::assertNull((new CalibreRepository($pdo))->findByUuid('does-not-exist', CatalogFilter::none()));
    }

    #[Test]
    public function findByUuidRespectsTheCatalogFilter(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        $id = InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Secret', 'tags' => ['Adulte']]);
        $uuid = (string) $pdo->query("SELECT uuid FROM books WHERE id = {$id}")->fetchColumn();

        $filter = CatalogFilter::forUser($this->user(deniedTags: ['Adulte']));

        self::assertNull((new CalibreRepository($pdo))->findByUuid($uuid, $filter));
    }

    #[Test]
    public function listChangedSinceNullReturnsTheWholeLibrary(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'A', 'timestamp' => '2024-01-01 00:00:00']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'B', 'timestamp' => '2024-06-01 00:00:00']);

        $books = (new CalibreRepository($pdo))->listChangedSince(null, 100, CatalogFilter::none());

        self::assertCount(2, $books);
    }

    #[Test]
    public function listChangedSinceOnlyReturnsBooksModifiedAfterTheGivenDate(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Old', 'timestamp' => '2024-01-01 00:00:00']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'New', 'timestamp' => '2024-06-01 00:00:00']);

        $books = (new CalibreRepository($pdo))->listChangedSince(
            new DateTimeImmutable('2024-03-01 00:00:00'),
            100,
            CatalogFilter::none(),
        );

        self::assertCount(1, $books);
        self::assertSame('New', $books[0]->title);
    }

    #[Test]
    public function listChangedSinceOrdersAscendingForStablePagination(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Newest', 'timestamp' => '2024-06-01 00:00:00']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Oldest', 'timestamp' => '2024-01-01 00:00:00']);

        $books = (new CalibreRepository($pdo))->listChangedSince(null, 100, CatalogFilter::none());

        self::assertSame(['Oldest', 'Newest'], array_map(static fn ($b) => $b->title, $books));
    }

    #[Test]
    public function listChangedSinceRespectsTheLimit(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        for ($i = 1; $i <= 5; $i++) {
            InMemoryCalibreDatabase::insertBook($pdo, ['title' => "Book {$i}", 'timestamp' => "2024-01-0{$i} 00:00:00"]);
        }

        $books = (new CalibreRepository($pdo))->listChangedSince(null, 2, CatalogFilter::none());

        self::assertCount(2, $books);
    }

    #[Test]
    public function listChangedSinceRespectsTheCatalogFilter(): void
    {
        $pdo = InMemoryCalibreDatabase::empty();
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Visible']);
        InMemoryCalibreDatabase::insertBook($pdo, ['title' => 'Hidden', 'tags' => ['Adulte']]);

        $filter = CatalogFilter::forUser($this->user(deniedTags: ['Adulte']));
        $books = (new CalibreRepository($pdo))->listChangedSince(null, 100, $filter);

        self::assertSame(['Visible'], array_map(static fn ($b) => $b->title, $books));
    }
}
