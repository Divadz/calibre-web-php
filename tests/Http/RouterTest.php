<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\Response;
use App\Http\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    #[Test]
    public function itDispatchesAMatchingGetRoute(): void
    {
        $router = new Router();
        $router->get('/', fn (): Response => Response::text('home'));

        $response = $router->dispatch('GET', '/');

        self::assertSame(200, $response->statusCode());
        self::assertSame('home', $response->body());
    }

    #[Test]
    public function itDispatchesAMatchingPostRoute(): void
    {
        $router = new Router();
        $router->post('/submit', fn (): Response => Response::text('submitted'));

        $response = $router->dispatch('POST', '/submit');

        self::assertSame('submitted', $response->body());
    }

    #[Test]
    public function itPassesRouteParametersToTheHandler(): void
    {
        $router = new Router();
        $router->get('/books/{id}', fn (string $id): Response => Response::text("book-{$id}"));

        $response = $router->dispatch('GET', '/books/42');

        self::assertSame('book-42', $response->body());
    }

    #[Test]
    public function itReturns404ForAnUnknownPath(): void
    {
        $router = new Router();
        $router->get('/', fn (): Response => Response::text('home'));

        $response = $router->dispatch('GET', '/does-not-exist');

        self::assertSame(404, $response->statusCode());
    }

    #[Test]
    public function itReturns405ForAKnownPathWithTheWrongMethod(): void
    {
        $router = new Router();
        $router->get('/only-get', fn (): Response => Response::text('ok'));

        $response = $router->dispatch('POST', '/only-get');

        self::assertSame(405, $response->statusCode());
    }

    #[Test]
    public function itIgnoresTheQueryStringWhenMatching(): void
    {
        $router = new Router();
        $router->get('/', fn (): Response => Response::text('home'));

        $response = $router->dispatch('GET', '/?foo=bar');

        self::assertSame(200, $response->statusCode());
    }
}
