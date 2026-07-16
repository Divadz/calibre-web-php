<?php

declare(strict_types=1);

namespace App\Tests\Controller\Kobo;

use App\Auth\RoleSet;
use App\Auth\UserRepository;
use App\Catalog\CalibreRepository;
use App\Catalog\CoverService;
use App\Controller\Kobo\KoboController;
use App\Http\HttpException;
use App\Http\Request;
use App\Kobo\SyncToken;
use App\Tests\Support\InMemoryCalibreDatabase;
use App\Tests\Support\InMemoryDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KoboControllerTest extends TestCase
{
    private UserRepository $users;

    private CalibreRepository $books;

    private \PDO $calibrePdo;

    protected function setUp(): void
    {
        $this->users = new UserRepository(InMemoryDatabase::migrated());
        $this->calibrePdo = InMemoryCalibreDatabase::empty();
        $this->books = new CalibreRepository($this->calibrePdo);

        $user = $this->users->create('famille', null, 'hash', RoleSet::none(), [], [], 'fr');
        $this->users->updateKoboSyncToken($user->id, 'the-token');
    }

    private function controller(Request $request): KoboController
    {
        return new KoboController(
            $this->users,
            $this->books,
            new CoverService('/tmp/lib', '/tmp/cache', '/tmp/placeholder.jpg'),
            $request,
            '/tmp/lib',
            'https://books.example.test',
        );
    }

    #[Test]
    public function anInvalidTokenIsUnauthorized(): void
    {
        $controller = $this->controller(Request::create('GET', '/kobo/wrong/v1/library/sync'));

        $this->expectException(HttpException::class);
        $controller->sync('wrong-token');
    }

    #[Test]
    public function aFirstSyncReturnsNewEntitlementsForEveryVisibleBook(): void
    {
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'A']);
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'B']);

        $response = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/sync'))->sync('the-token');

        $body = json_decode($response->body(), true);
        self::assertCount(2, $body);
        self::assertArrayHasKey('NewEntitlement', $body[0]);
    }

    #[Test]
    public function aSubsequentSyncOnlyReturnsBooksChangedSinceTheToken(): void
    {
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'Old', 'timestamp' => '2024-01-01 00:00:00']);

        $firstToken = SyncToken::empty()->withBooksLastModified(new \DateTimeImmutable('2024-06-01 00:00:00'))->encode();

        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'New', 'timestamp' => '2024-12-01 00:00:00']);

        $response = $this->controller(
            Request::create('GET', '/kobo/the-token/v1/library/sync', headers: ['x-kobo-synctoken' => $firstToken]),
        )->sync('the-token');

        $body = json_decode($response->body(), true);
        self::assertCount(1, $body);
        self::assertArrayHasKey('ChangedEntitlement', $body[0]);
        self::assertSame('New', $body[0]['ChangedEntitlement']['BookMetadata']['Title']);
    }

    #[Test]
    public function theResponseCarriesAnUpdatedSyncTokenHeader(): void
    {
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'A', 'timestamp' => '2024-01-01 00:00:00']);

        $response = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/sync'))->sync('the-token');

        $newToken = SyncToken::decode($response->headers()['x-kobo-synctoken']);
        self::assertEquals(new \DateTimeImmutable('2024-01-01 00:00:00'), $newToken->booksLastModified);
    }

    #[Test]
    public function aFullBatchSetsTheContinueHeader(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => "Book {$i}", 'timestamp' => sprintf('2024-01-%02d 00:00:00', ($i % 28) + 1)]);
        }

        $response = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/sync'))->sync('the-token');

        self::assertSame('continue', $response->headers()['x-kobo-sync'] ?? null);
    }

    #[Test]
    public function aPartialBatchDoesNotSetTheContinueHeader(): void
    {
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'Only one']);

        $response = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/sync'))->sync('the-token');

        self::assertArrayNotHasKey('x-kobo-sync', $response->headers());
    }

    #[Test]
    public function syncRespectsTheCatalogFilter(): void
    {
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'Visible']);
        InMemoryCalibreDatabase::insertBook($this->calibrePdo, ['title' => 'Hidden', 'tags' => ['Adulte']]);
        $this->users->update(
            $this->users->findByKoboSyncToken('the-token')->id,
            null,
            RoleSet::none(),
            [],
            ['Adulte'],
            'fr',
        );

        $response = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/sync'))->sync('the-token');

        $body = json_decode($response->body(), true);
        self::assertCount(1, $body);
    }

    #[Test]
    public function metadataReturnsNotFoundForAnUnknownUuid(): void
    {
        $controller = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/nope/metadata'));

        $this->expectException(HttpException::class);
        $controller->metadata('the-token', 'does-not-exist');
    }

    #[Test]
    public function tagsReturnsAnEmptyListSinceShelvesAreNotYetImplemented(): void
    {
        $response = $this->controller(Request::create('GET', '/kobo/the-token/v1/library/tags'))->tags('the-token');

        self::assertSame('[]', $response->body());
    }
}
