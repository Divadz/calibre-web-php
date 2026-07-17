<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Metadata\MangaDexProvider;
use App\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MangaDexProviderTest extends TestCase
{
    #[Test]
    public function parsesMangaIntoExternalMetadata(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, [
            'data' => [
                [
                    'id' => 'abc-123',
                    'attributes' => [
                        'title' => ['en' => 'One Piece'],
                        'description' => ['fr' => 'Luffy cherche le trésor.', 'en' => 'Luffy seeks treasure.'],
                        'year' => 1997,
                        'tags' => [
                            ['attributes' => ['name' => ['en' => 'Adventure']]],
                            ['attributes' => ['name' => ['en' => 'Comedy']]],
                        ],
                    ],
                    'relationships' => [
                        ['type' => 'author', 'attributes' => ['name' => 'Eiichiro Oda']],
                        ['type' => 'artist', 'attributes' => ['name' => 'Eiichiro Oda']],
                        ['type' => 'cover_art', 'attributes' => ['fileName' => 'cover1.jpg']],
                    ],
                ],
            ],
        ]);

        $results = (new MangaDexProvider($http))->search('one piece');

        self::assertCount(1, $results);
        $meta = $results[0];
        self::assertSame('One Piece', $meta->title);
        self::assertSame(['Eiichiro Oda'], $meta->authors); // dédupliqué (author + artist)
        self::assertSame('1997', $meta->publishedDate);
        self::assertSame('Luffy cherche le trésor.', $meta->description); // fr prioritaire
        self::assertSame(['Adventure', 'Comedy'], $meta->categories);
        self::assertSame('https://uploads.mangadex.org/covers/abc-123/cover1.jpg.256.jpg', $meta->thumbnailUrl);
    }

    #[Test]
    public function fallsBackToAltTitleWhenMainTitleMissing(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, [
            'data' => [
                [
                    'id' => 'x',
                    'attributes' => ['title' => [], 'altTitles' => [['ja-ro' => 'Naruto']]],
                    'relationships' => [],
                ],
            ],
        ]);

        $results = (new MangaDexProvider($http))->search('naruto');

        self::assertCount(1, $results);
        self::assertSame('Naruto', $results[0]->title);
    }

    #[Test]
    public function buildsSearchUrlWithTitleAndLimit(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, ['data' => []]);

        (new MangaDexProvider($http))->search('dragon ball', 3);

        $url = $http->sends[0]['url'];
        self::assertStringContainsString('/manga?title=dragon%20ball', $url);
        self::assertStringContainsString('limit=3', $url);
    }

    #[Test]
    public function returnsEmptyOnBlankQueryWithoutCallingHttp(): void
    {
        $http = new FakeHttpClient();

        self::assertSame([], (new MangaDexProvider($http))->search('  '));
        self::assertSame([], $http->sends);
    }

    #[Test]
    public function returnsEmptyOnHttpError(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(503, 'unavailable');

        self::assertSame([], (new MangaDexProvider($http))->search('x'));
    }
}
