<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Metadata\GoogleBooksProvider;
use App\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GoogleBooksProviderTest extends TestCase
{
    #[Test]
    public function parsesVolumesIntoExternalMetadata(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, [
            'items' => [
                [
                    'volumeInfo' => [
                        'title' => 'Le Hobbit',
                        'subtitle' => 'Un aller et retour',
                        'authors' => ['J.R.R. Tolkien'],
                        'publisher' => 'Christian Bourgois',
                        'publishedDate' => '2012-10-04',
                        'description' => 'Bilbo part à l\'aventure.',
                        'categories' => ['Fantasy', 'Aventure'],
                        'imageLinks' => ['thumbnail' => 'http://books.google/img?id=1'],
                        'industryIdentifiers' => [
                            ['type' => 'ISBN_13', 'identifier' => '9782267023305'],
                            ['type' => 'OTHER', 'identifier' => 'XYZ'],
                        ],
                    ],
                ],
            ],
        ]);

        $results = (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes'))->search('hobbit tolkien');

        self::assertCount(1, $results);
        $meta = $results[0];
        self::assertSame('Le Hobbit : Un aller et retour', $meta->title);
        self::assertSame(['J.R.R. Tolkien'], $meta->authors);
        self::assertSame('Christian Bourgois', $meta->publisher);
        self::assertSame('2012-10-04', $meta->publishedDate);
        self::assertSame(['Fantasy', 'Aventure'], $meta->categories);
        // http → https forcé pour éviter le contenu mixte.
        self::assertSame('https://books.google/img?id=1', $meta->thumbnailUrl);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame('9782267023305', $meta->identifiers[0]->value);
        self::assertSame('other', $meta->identifiers[1]->type);
    }

    #[Test]
    public function buildsQueryUrlWithEncodedTermsAndPrintTypeBooks(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['items' => []]);

        (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes'))->search('foo bar', 3);

        $url = $http->sends[0]['url'];
        self::assertStringContainsString('q=foo%20bar', $url);
        self::assertStringContainsString('maxResults=3', $url);
        self::assertStringContainsString('printType=books', $url);
    }

    #[Test]
    public function biasesTowardsFrenchEditionsByDefault(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['items' => []]);

        (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes'))->search('foo');

        self::assertStringContainsString('langRestrict=fr', $http->sends[0]['url']);
    }

    #[Test]
    public function omitsLanguageRestrictionWhenDisabled(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['items' => []]);

        (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes', languageRestriction: null))->search('foo');

        self::assertStringNotContainsString('langRestrict', $http->sends[0]['url']);
    }

    #[Test]
    public function appendsApiKeyToUrlWhenConfigured(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['items' => []]);

        (new GoogleBooksProvider($http, 'secret-key', 'https://api.test/volumes'))->search('foo');

        self::assertStringContainsString('key=secret-key', $http->sends[0]['url']);
    }

    #[Test]
    public function omitsKeyParameterWhenNoApiKey(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['items' => []]);

        (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes'))->search('foo');

        self::assertStringNotContainsString('key=', $http->sends[0]['url']);
    }

    #[Test]
    public function retriesOnServerErrorThenSucceeds(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(503, 'Service temporarily unavailable.');
        $http->queueSend(503, 'Service temporarily unavailable.');
        $http->queueSend(200, ['items' => [['volumeInfo' => ['title' => 'Enfin']]]]);

        $provider = new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes', retryDelayMicros: 0);
        $results = $provider->search('anything');

        self::assertCount(3, $http->sends); // 2 échecs + 1 succès
        self::assertCount(1, $results);
        self::assertSame('Enfin', $results[0]->title);
    }

    #[Test]
    public function givesUpAfterMaxAttemptsOnPersistentServerError(): void
    {
        $http = new FakeHttpClient();
        foreach (range(1, 4) as $ignored) {
            $http->queueSend(503, 'Service temporarily unavailable.');
        }

        $provider = new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes', retryDelayMicros: 0);

        self::assertSame([], $provider->search('anything'));
        self::assertCount(4, $http->sends); // maxAttempts par défaut
    }

    #[Test]
    public function returnsEmptyOnBlankQueryWithoutCallingHttp(): void
    {
        $http = new FakeHttpClient();

        self::assertSame([], (new GoogleBooksProvider($http))->search('   '));
        self::assertSame([], $http->sends);
    }

    #[Test]
    public function returnsEmptyOnHttpErrorStatus(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(503, 'Service Unavailable');

        self::assertSame([], (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes'))->search('anything'));
    }

    #[Test]
    public function returnsEmptyOnInvalidJson(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, 'not json at all');

        self::assertSame([], (new GoogleBooksProvider($http, endpoint: 'https://api.test/volumes'))->search('anything'));
    }
}
