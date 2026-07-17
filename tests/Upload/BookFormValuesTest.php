<?php

declare(strict_types=1);

namespace App\Tests\Upload;

use App\Catalog\Author;
use App\Catalog\Book;
use App\Catalog\Identifier;
use App\Catalog\Series;
use App\Metadata\ExternalMetadata;
use App\Upload\BookFormValues;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BookFormValuesTest extends TestCase
{
    #[Test]
    public function fromExternalMapsFieldsToFormConventions(): void
    {
        $meta = new ExternalMetadata(
            title: 'Le Hobbit',
            authors: ['J.R.R. Tolkien', 'Autre'],
            publisher: 'Bourgois',
            publishedDate: '2012-10-04',
            description: 'Résumé.',
            categories: ['Fantasy', 'Aventure'],
            identifiers: [new Identifier('isbn', '9782267023305')],
        );

        $values = BookFormValues::fromExternal($meta);

        self::assertSame('Le Hobbit', $values['title']);
        self::assertSame('J.R.R. Tolkien & Autre', $values['authors']);
        self::assertSame('Bourgois', $values['publisher']);
        self::assertSame('Fantasy, Aventure', $values['tags']);
        self::assertSame('Résumé.', $values['comment']);
        self::assertSame('isbn:9782267023305', $values['identifiers']);
        self::assertSame('2012-10-04', $values['pubdate']);
        self::assertSame('', $values['series']); // non fourni par Google
    }

    #[Test]
    public function fromExternalNormalisesPartialDates(): void
    {
        self::assertSame('2011-01-01', BookFormValues::fromExternal(new ExternalMetadata('t', publishedDate: '2011'))['pubdate']);
        self::assertSame('2011-05-01', BookFormValues::fromExternal(new ExternalMetadata('t', publishedDate: '2011-05'))['pubdate']);
        self::assertSame('', BookFormValues::fromExternal(new ExternalMetadata('t', publishedDate: 'inconnu'))['pubdate']);
    }

    #[Test]
    public function mergeLetsNonEmptyOverlayWinAndKeepsBaseOtherwise(): void
    {
        $base = ['title' => 'Ancien', 'series' => 'Ma Série', 'publisher' => 'Éditeur A'];
        $overlay = ['title' => 'Nouveau', 'series' => '', 'publisher' => '   '];

        $merged = BookFormValues::merge($base, $overlay);

        self::assertSame('Nouveau', $merged['title']);   // écrasé
        self::assertSame('Ma Série', $merged['series']);  // conservé (overlay vide)
        self::assertSame('Éditeur A', $merged['publisher']); // conservé (overlay blanc)
    }

    #[Test]
    public function fromBookMapsExistingFields(): void
    {
        $book = new Book(
            id: 1,
            title: 'Dune',
            authors: [new Author(1, 'Frank Herbert', 'Herbert, Frank')],
            series: new Series(1, 'Dune'),
            seriesIndex: 1.0,
            publisher: 'Robert Laffont',
            rating: 8,
            tags: ['SF', 'Classique'],
            languages: ['fra'],
            identifiers: [new Identifier('isbn', '123')],
            comment: 'Épice.',
            formats: [],
            path: 'Herbert/Dune',
            hasCover: false,
            uuid: 'x',
            timestamp: new DateTimeImmutable(),
            pubdate: new DateTimeImmutable('1965-08-01'),
            lastModified: new DateTimeImmutable(),
            titleSort: 'Dune',
            authorSort: 'Herbert, Frank',
        );

        $values = BookFormValues::fromBook($book);

        self::assertSame('Dune', $values['title']);
        self::assertSame('Dune', $values['title_sort']);
        self::assertSame('Frank Herbert', $values['authors']);
        self::assertSame('Herbert, Frank', $values['author_sort']);
        self::assertSame('Dune', $values['series']);
        self::assertSame('1', $values['series_index']);
        self::assertSame('SF, Classique', $values['tags']);
        self::assertSame('fra', $values['languages']);
        self::assertSame('4', $values['rating']); // 8/2 étoiles
        self::assertSame('1965-08-01', $values['pubdate']);
        self::assertSame('isbn:123', $values['identifiers']);
    }
}
