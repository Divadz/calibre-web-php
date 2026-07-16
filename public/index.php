<?php

declare(strict_types=1);

use App\Auth\AuthContextResolver;
use App\Auth\AuthService;
use App\Auth\PasswordHasher;
use App\Auth\RememberMeCookie;
use App\Auth\RemoteAuthTokenRepository;
use App\Auth\RemoteLoginService;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Catalog\CalibreRepository;
use App\Catalog\CoverService;
use App\Config\Config;
use App\Controller\Admin\UserController;
use App\Controller\Auth\LoginController;
use App\Controller\Auth\LogoutController;
use App\Controller\Auth\RemoteLoginController;
use App\Controller\Catalog\BookController;
use App\Controller\Catalog\CatalogController;
use App\Database\Connection;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Logging\LoggerFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
$config = Config::fromEnvFile($projectRoot);

date_default_timezone_set($config->get('APP_TIMEZONE', 'UTC') ?? 'UTC');

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => !empty($_SERVER['HTTPS']),
]);

try {
    $logger = LoggerFactory::create($config);
    $connection = new Connection($config);
    $request = Request::fromGlobals();
    $secureCookies = !empty($_SERVER['HTTPS']);
    $libraryDirectory = dirname($config->resolvePath($config->getRequired('CALIBRE_LIBRARY_PATH')));

    $twig = new Environment(
        new FilesystemLoader($config->resolvePath('templates')),
        [
            'cache' => $config->isProduction() ? $config->resolvePath('var/cache/twig') : false,
            'debug' => $config->isDebug(),
            // Explicite : auto_reload est sinon implicitement lié à debug (donc désactivé en
            // production), et Twig sert alors indéfiniment un template compilé périmé après
            // un déploiement — constaté en prod le 2026-07-16 (barre de nav absente après
            // mise à jour de layout.twig). Le coût d'un stat() par template est négligeable ici.
            'auto_reload' => true,
        ],
    );

    $users = new UserRepository($connection->app());
    $sessions = new SessionRepository($connection->app());
    $hasher = new PasswordHasher();
    $auth = new AuthService($users, $sessions, $hasher);
    $rememberMeCookie = new RememberMeCookie($config->getRequired('APP_SECRET'));
    $remoteTokens = new RemoteAuthTokenRepository($connection->app());
    $remoteLogin = new RemoteLoginService($remoteTokens, $users, $auth);

    $authContext = (new AuthContextResolver($auth, $rememberMeCookie))->resolve($request);
    $twig->addGlobal('currentUser', $authContext->user());

    $books = new CalibreRepository($connection->calibre());
    $covers = new CoverService(
        $libraryDirectory,
        $config->resolvePath('var/cache/covers'),
        $config->resolvePath('public/assets/img/generic_cover.jpg'),
    );

    $router = new Router();

    $catalogController = new CatalogController($books, $authContext, $request, $twig);
    $router->get('/', $catalogController->index(...));
    $router->get('/search', $catalogController->search(...));

    $bookController = new BookController($books, $covers, $authContext, $request, $twig, $libraryDirectory);
    $router->get('/book/{id}', $bookController->show(...));
    $router->get('/cover/{id}', $bookController->cover(...));
    $router->get('/download/{id}/{format}', $bookController->download(...));

    $loginController = new LoginController($auth, $rememberMeCookie, $request, $twig, $secureCookies);
    $router->get('/login', $loginController->show(...));
    $router->post('/login', $loginController->submit(...));
    $router->get('/logout', new LogoutController($auth, $authContext));

    $remoteLoginController = new RemoteLoginController($remoteLogin, $authContext, $request, $twig);
    $router->get('/remote/login', $remoteLoginController->show(...));
    $router->get('/verify/{token}', $remoteLoginController->verify(...));
    $router->post('/ajax/verify-token', $remoteLoginController->pollStatus(...));

    $userController = new UserController($users, $hasher, $authContext, $request, $twig);
    $router->get('/admin/users', $userController->index(...));
    $router->get('/admin/users/new', $userController->newForm(...));
    $router->post('/admin/users/new', $userController->create(...));
    $router->get('/admin/users/{id}/edit', $userController->editForm(...));
    $router->post('/admin/users/{id}/edit', $userController->update(...));
    $router->post('/admin/users/{id}/delete', $userController->delete(...));

    $response = $router->dispatch($request->method, $request->path);
} catch (HttpException $exception) {
    if ($exception->statusCode() === 401 && !str_starts_with($request->path, '/ajax/')) {
        $response = Response::redirect('/login?next=' . rawurlencode($request->path));
    } else {
        $response = Response::html(
            '<h1>' . $exception->statusCode() . '</h1><p>' . htmlspecialchars($exception->getMessage(), ENT_QUOTES) . '</p>',
            $exception->statusCode(),
        );
    }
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
