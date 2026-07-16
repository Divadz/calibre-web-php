<?php

declare(strict_types=1);

namespace App\Http;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;

use function FastRoute\simpleDispatcher;

/**
 * Fine enveloppe autour de nikic/fast-route (§4.4 du cahier des charges : routeur léger,
 * pas de framework complet).
 */
final class Router
{
    /** @var list<array{0: string, 1: string, 2: callable}> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->routes[] = ['GET', $path, $handler];
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes[] = ['POST', $path, $handler];
    }

    public function put(string $path, callable $handler): void
    {
        $this->routes[] = ['PUT', $path, $handler];
    }

    public function dispatch(string $method, string $uri): Sendable
    {
        $dispatcher = simpleDispatcher(function (RouteCollector $collector): void {
            foreach ($this->routes as [$httpMethod, $path, $handler]) {
                $collector->addRoute($httpMethod, $path, $handler);
            }
        });

        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $routeInfo = $dispatcher->dispatch($method, $path);

        return match ($routeInfo[0]) {
            Dispatcher::NOT_FOUND => Response::html('<h1>404</h1><p>Page introuvable.</p>', 404),
            Dispatcher::METHOD_NOT_ALLOWED => Response::html('<h1>405</h1><p>Méthode non autorisée.</p>', 405),
            Dispatcher::FOUND => $this->invoke($routeInfo[1], $routeInfo[2]),
            default => Response::html('<h1>500</h1><p>Erreur de routage.</p>', 500),
        };
    }

    /**
     * @param array<string, string> $vars
     */
    private function invoke(callable $handler, array $vars): Sendable
    {
        return $handler(...$vars);
    }
}
