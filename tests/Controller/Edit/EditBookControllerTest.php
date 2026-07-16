<?php

declare(strict_types=1);

namespace App\Tests\Controller\Edit;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Auth\RoleSet;
use App\Auth\User;
use App\Catalog\BookMetadata;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CatalogFilter;
use App\Controller\Edit\EditBookController;
use App\Http\HttpException;
use App\Http\Request;
use App\Tests\Support\InMemoryCalibreDatabase;
use App\Upload\MetadataExtractorRegistry;
use App\Upload\UploadValidator;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class EditBookControllerTest extends TestCase
{
    private PDO $pdo;

    private string $libraryDir;

    private CalibreWriter $writer;

    private CalibreRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = InMemoryCalibreDatabase::empty(withTriggers: true);
        $this->libraryDir = sys_get_temp_dir() . '/cwphp-ctrl-' . bin2hex(random_bytes(6));
        mkdir($this->libraryDir, 0775, true);
        $this->writer = new CalibreWriter($this->pdo, $this->libraryDir);
        $this->repository = new CalibreRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->libraryDir . '/*') ?: [] as $entry) {
            is_dir($entry) ? $this->rrmdir($entry) : @unlink($entry);
        }
        @rmdir($this->libraryDir);
    }

    #[Test]
    public function updateRequiresEditRole(): void
    {
        $bookId = $this->seedBook();
        $controller = $this->controllerFor($this->user(Role::Download), Request::create('POST', "/book/{$bookId}/edit"));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/Édition des métadonnées/');
        $controller->update((string) $bookId);
    }

    #[Test]
    public function updatePersistsSubmittedMetadata(): void
    {
        $bookId = $this->seedBook();
        $request = Request::create('POST', "/book/{$bookId}/edit", post: [
            'title' => 'Titre modifié',
            'authors' => 'Nouvel Auteur',
            'tags' => 'Roman, Aventure',
            'rating' => '5',
        ]);
        $controller = $this->controllerFor($this->user(Role::Edit), $request);

        $response = $controller->update((string) $bookId);

        self::assertSame(302, $response->statusCode());
        $book = $this->repository->findById($bookId, CatalogFilter::none());
        self::assertNotNull($book);
        self::assertSame('Titre modifié', $book->title);
        self::assertSame(['Nouvel Auteur'], $book->authorNames());
        self::assertSame(['Aventure', 'Roman'], $book->tags);
        self::assertSame(10, $book->rating);
    }

    #[Test]
    public function deleteRequiresDeleteRole(): void
    {
        $bookId = $this->seedBook();
        $controller = $this->controllerFor($this->user(Role::Edit), Request::create('POST', "/book/{$bookId}/delete"));

        $this->expectException(HttpException::class);
        $controller->delete((string) $bookId);
    }

    #[Test]
    public function deleteRemovesTheBook(): void
    {
        $bookId = $this->seedBook();
        $controller = $this->controllerFor($this->user(Role::Delete), Request::create('POST', "/book/{$bookId}/delete"));

        $response = $controller->delete((string) $bookId);

        self::assertSame(302, $response->statusCode());
        self::assertNull($this->repository->findById($bookId, CatalogFilter::none()));
    }

    #[Test]
    public function editingAnUnknownBookReturnsNotFound(): void
    {
        $controller = $this->controllerFor($this->user(Role::Edit), Request::create('POST', '/book/999/edit'));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Livre introuvable.');
        $controller->update('999');
    }

    private function seedBook(): int
    {
        $source = $this->libraryDir . '/src.epub';
        file_put_contents($source, 'x');

        return $this->writer->create(BookMetadata::create('Titre initial', ['Auteur Initial']), $source, 'EPUB');
    }

    private function controllerFor(User $user, Request $request): EditBookController
    {
        return new EditBookController(
            $this->repository,
            $this->writer,
            MetadataExtractorRegistry::default(),
            new UploadValidator(),
            new AuthContext($user),
            $request,
            new Environment(new ArrayLoader()),
        );
    }

    private function user(Role ...$roles): User
    {
        return new User(1, 'tester', null, 'hash', RoleSet::fromRoles(...$roles), [], [], 'fr');
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            is_dir($full) ? $this->rrmdir($full) : @unlink($full);
        }
        @rmdir($dir);
    }
}
