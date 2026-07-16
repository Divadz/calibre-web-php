<?php

declare(strict_types=1);

use App\Config\Config;
use App\Controller\HomeController;
use App\Database\Connection;
use App\Http\Response;
use App\Http\Router;
use App\Logging\LoggerFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
$config = Config::fromEnvFile($projectRoot);

date_default_timezone_set($config->get('APP_TIMEZONE', 'UTC') ?? 'UTC');

try {
    $logger = LoggerFactory::create($config);
    $connection = new Connection($config);

    $twig = new Environment(
        new FilesystemLoader($config->resolvePath('templates')),
        [
            'cache' => $config->isProduction() ? $config->resolvePath('var/cache/twig') : false,
            'debug' => $config->isDebug(),
        ],
    );

    $router = new Router();
    $router->get('/', new HomeController($connection, $twig));

    $response = $router->dispatch(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $_SERVER['REQUEST_URI'] ?? '/',
    );
} catch (\Throwable $exception) {
    if (isset($logger)) {
        $logger->error('Erreur non interceptée', ['exception' => $exception]);
    } else {
        error_log((string) $exception);
    }

    $body = $config->isDebug()
        ? '<h1>500</h1><pre>' . htmlspecialchars((string) $exception, ENT_QUOTES) . '</pre>'
        : '<h1>500</h1><p>Une erreur est survenue.</p>';

    $response = Response::html($body, 500);
}

$response->send();
