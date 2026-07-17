<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Metadata\OpenLibraryProvider;
use App\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OpenLibraryProviderTest extends TestCase
{
    #[Test]
    public function parsesDocsIntoExternalMetadata(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, [
            'docs' => [
                [
                    'title' => 'Le Hobbit',
                    'author_name' => ['J.R.R. Tolkien'],
                    'first_publish_year' => 1937,
                    'publisher' => ['Christian Bourgois', 'Stock'],
                    'isbn' => ['9782267023305', '2267023300'],
                    'cover_i' => 8231856,
                    'subject' => ['Fantasy', 'Aventure', 'Hobbits', 'Nains', 'Dragons', 'Quêtes', 'Magie'],
                ],
            ],
        ]);

        $results = (new OpenLibraryProvider($http, 'https://ol.test/search.json'))->search('hobbit tolkien');

        self::assertCount(1, $results);
        $meta = $results[0];
        self::assertSame('Le Hobbit', $meta->title);
        self::assertSame(['J.R.R. Tolkien'], $meta->authors);
        self::assertSame('Christian Bourgois', $meta->publisher); // premier éditeur seulement
        self::assertSame('1937', $meta->publishedDate);
        self::assertNull($meta->description); // search.json n'en fournit pas
        self::assertCount(5, $meta->categories); // sujets tronqués à 5
        self::assertSame('https://covers.openlibrary.org/b/id/8231856-M.jpg', $meta->thumbnailUrl);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame('9782267023305', $meta->identifiers[0]->value);
    }

    #[Test]
    public function skipsDocsWithoutTitle(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['docs' => [['author_name' => ['Anon']], ['title' => 'Vrai livre']]]);

        $results = (new OpenLibraryProvider($http, 'https://ol.test/search.json'))->search('x');

        self::assertCount(1, $results);
        self::assertSame('Vrai livre', $results[0]->title);
    }

    #[Test]
    public function buildsEncodedQueryUrl(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['docs' => []]);

        (new OpenLibraryProvider($http, 'https://ol.test/search.json'))->search('foo bar', 4);

        $url = $http->sends[0]['url'];
        self::assertStringContainsString('q=foo%20bar', $url);
        self::assertStringContainsString('limit=4', $url);
    }

    #[Test]
    public function returnsEmptyOnBlankQueryWithoutCallingHttp(): void
    {
        $http = new FakeHttpClient();

        self::assertSame([], (new OpenLibraryProvider($http))->search('  '));
        self::assertSame([], $http->sends);
    }

    #[Test]
    public function returnsEmptyOnHttpErrorStatus(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(500, 'boom');

        self::assertSame([], (new OpenLibraryProvider($http, 'https://ol.test/search.json'))->search('x'));
    }
}
