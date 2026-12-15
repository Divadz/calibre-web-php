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
use App\Controller\Admin\TaskController;
use App\Controller\Admin\UserController;
use App\Controller\Auth\LoginController;
use App\Controller\Auth\LogoutController;
use App\Controller\Auth\RemoteLoginController;
use App\Controller\Catalog\BookController;
use App\Controller\Catalog\CatalogController;
use App\Controller\Edit\EditBookController;
use App\Controller\Kobo\KoboController;
use App\Controller\Opds\OpdsController;
use App\Catalog\CalibreWriter;
use App\Database\Connection;
use App\Http\HttpException;
use App\Upload\MetadataExtractorRegistry;
use App\Upload\UploadValidator;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Logging\LoggerFactory;
use App\Mail\MailerService;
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
    $baseUrl = ($secureCookies ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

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
    $twig->addFunction(new \Twig\TwigFunction('mime_type', \App\Catalog\MimeTypes::forExtension(...)));
    // Assainissement HTML des commentaires Calibre (§6.7) : marqué is_safe pour un rendu direct
    // sans double-échappement (le filtre garantit lui-même l'innocuité du HTML retourné).
    $commentSanitizer = new \App\Security\CommentSanitizer();
    $twig->addFilter(new \Twig\TwigFilter('sanitize_html', $commentSanitizer->sanitize(...), ['is_safe' => ['html']]));
    $twig->addFilter(new \Twig\TwigFilter('filesize_h', \App\Admin\ByteSize::humanize(...)));
    $twig->addGlobal('baseUrl', $baseUrl);

    $users = new UserRepository($connection->app());
    $sessions = new SessionRepository($connection->app());
    $hasher = new PasswordHasher();
    $auth = new AuthService($users, $sessions, $hasher);
    $rememberMeCookie = new RememberMeCookie($config->getRequired('APP_SECRET'));
    $remoteTokens = new RemoteAuthTokenRepository($connection->app());
    $remoteLogin = new RemoteLoginService($remoteTokens, $users, $auth);

    $authContext = (new AuthContextResolver($auth, $rememberMeCookie))->resolve($request);
    $twig->addGlobal('currentUser', $authContext->user());

    // Internationalisation FR + EN (§10) : langue = choix explicite (?lang, mémorisé en session) →
    // préférence de l'utilisateur → en-tête Accept-Language → défaut FR. Filtre Twig `trans` à repli
    // gracieux (chaîne non traduite = affichée en français).
    if (is_string($request->query['lang'] ?? null)) {
        $_SESSION['lang'] = (string) $request->query['lang'];
    }
    $locale = \App\I18n\LocaleResolver::resolve([
        $_SESSION['lang'] ?? null,
        $authContext->user()?->locale,
        $request->header('Accept-Language'),
    ]);
    $translator = (new \App\I18n\TranslatorFactory($config->resolvePath('translations')))->forLocale($locale);
    $twig->addFilter(new \Twig\TwigFilter('trans', $translator->translate(...)));
    $twig->addGlobal('currentLocale', $locale);

    $books = new CalibreRepository($connection->calibre());
    $customColumns = new \App\Catalog\CustomColumnRepository($connection->calibre());
    $covers = new CoverService(
        $libraryDirectory,
        // Cache dans un dossier SERVI STATIQUEMENT par Apache (/assets/covers/…) : les vignettes
        // déjà générées sont livrées sans démarrer PHP (les <img> pointent dessus, /cover ne sert
        // plus que de repli en cas de cache manquant). Évite la saturation des process (§6.6).
        $config->resolvePath('public/assets/covers'),
        $config->resolvePath('public/assets/img/generic_cover.jpg'),
    );

    $router = new Router();

    $catalogController = new CatalogController($books, $authContext, $request, $twig);
    $router->get('/', $catalogController->index(...));
    $router->get('/search', $catalogController->search(...));
    $router->get('/manga', $catalogController->manga(...));

    // Navigation par colonne perso « étagère » (§7.1).
    $shelfController = new \App\Controller\Catalog\ShelfController($customColumns, $books, $authContext, $request, $twig);
    $router->get('/shelves', $shelfController->index(...));
    $router->get('/shelf', $shelfController->browse(...));

    $mailer = new MailerService(
        $config->get('MAIL_HOST'),
        $config->get('MAIL_PORT') !== null ? (int) $config->get('MAIL_PORT') : null,
        $config->get('MAIL_USERNAME'),
        $config->get('MAIL_PASSWORD'),
        $config->get('MAIL_ENCRYPTION', 'tls') ?? 'tls',
        $config->get('MAIL_FROM_ADDRESS', 'no-reply@example.test') ?? 'no-reply@example.test',
        $config->get('MAIL_FROM_NAME', 'Calibre-Web PHP') ?? 'Calibre-Web PHP',
    );

    // Moteurs de conversion configurés (§8.x) : une option d'UI n'apparaît que si son moteur l'est.
    $cloudConvertEnabled = ($config->get('CLOUDCONVERT_API_KEY', '') ?? '') !== '';
    $kepubifyBinary = $config->get('KEPUBIFY_BINARY_PATH');
    $kepubifyEnabled = $kepubifyBinary !== null && $kepubifyBinary !== '' && is_file($config->resolvePath($kepubifyBinary));

    $tasks = new \App\Task\TaskRepository($connection->app());

    $bookController = new BookController($books, $covers, $mailer, $authContext, $request, $twig, $libraryDirectory, $cloudConvertEnabled, $kepubifyEnabled, $customColumns);
    $router->get('/book/{id}', $bookController->show(...));
    $router->get('/cover/{id}', $bookController->cover(...));
    $router->get('/download/{id}/{format}', $bookController->download(...));
    $router->post('/book/{id}/send-to-kindle/{format}', $bookController->sendToKindle(...));

    $conversionController = new \App\Controller\Conversion\ConversionController($books, $tasks, $authContext, $request);
    $router->post('/book/{id}/convert', $conversionController->convert(...));

    $writer = new CalibreWriter($connection->calibre(), $libraryDirectory);
    $editController = new EditBookController(
        $books,
        $writer,
        MetadataExtractorRegistry::default(),
        new UploadValidator(),
        $authContext,
        $request,
        $twig,
        $customColumns,
    );
    $router->get('/upload', $editController->uploadForm(...));
    $router->post('/upload', $editController->upload(...));
    $router->get('/book/{id}/edit', $editController->editForm(...));
    $router->post('/book/{id}/edit', $editController->update(...));
    $router->post('/book/{id}/delete', $editController->delete(...));

    // Recherche de métadonnées externes (§7.1) : on agrège plusieurs sources sans clé (MangaDex pour
    // les mangas, BnF pour les livres FR, Open Library en repli généraliste) et Google Books en plus
    // SI une clé API est configurée (sans clé, Google renvoie 429 sur le quota mutualisé). Chaque
    // candidat est étiqueté par sa source pour que l'utilisateur choisisse dans une bibliothèque mixte.
    $metadataHttp = new \App\Conversion\CurlHttpClient();
    $googleBooksKey = $config->get('GOOGLE_BOOKS_API_KEY', '') ?? '';
    $metadataProviders = [
        new \App\Metadata\MangaDexProvider($metadataHttp),
        new \App\Metadata\BnfProvider($metadataHttp),
    ];
    if ($googleBooksKey !== '') {
        $metadataProviders[] = new \App\Metadata\GoogleBooksProvider($metadataHttp, $googleBooksKey);
    }
    $metadataProviders[] = new \App\Metadata\OpenLibraryProvider($metadataHttp);
    $externalMetadataController = new \App\Controller\Metadata\ExternalMetadataController(
        $books,
        new \App\Metadata\AggregateMetadataProvider(...$metadataProviders),
        $authContext,
        $request,
        $twig,
    );
    $router->get('/book/{id}/metadata/search', $externalMetadataController->search(...));
    $router->post('/book/{id}/metadata/apply', $externalMetadataController->apply(...));

    // Auto-complétion des champs d'édition (auteurs, série, éditeur, tags, langue) — §5.6.
    $suggestions = new \App\Catalog\SuggestionRepository($connection->calibre());
    $suggestController = new \App\Controller\Edit\SuggestController(
        $suggestions,
        $authContext,
        $request,
    );
    $router->get('/api/suggest', $suggestController->suggest(...));

    $opdsController = new OpdsController($books, $authContext, $request, $twig);
    $router->get('/opds/', $opdsController->root(...));
    $router->get('/opds/search.xml', $opdsController->openSearchDescription(...));
    $router->get('/opds/new', $opdsController->new(...));
    $router->get('/opds/search', $opdsController->search(...));

    $koboController = new KoboController($users, $books, $covers, $request, $libraryDirectory, $baseUrl, $commentSanitizer);
    $router->get('/kobo/{token}/v1/initialization', $koboController->initialization(...));
    $router->post('/kobo/{token}/v1/initialization', $koboController->initialization(...));
    $router->get('/kobo/{token}/v1/library/sync', $koboController->sync(...));
    $router->get('/kobo/{token}/v1/library/{uuid}/metadata', $koboController->metadata(...));
    $router->get('/kobo/{token}/v1/books/{uuid}/download/{format}', $koboController->download(...));
    $router->get('/kobo/{token}/v1/books/{uuid}/cover', $koboController->cover(...));
    $router->put('/kobo/{token}/v1/library/{uuid}/state', $koboController->state(...));
    $router->get('/kobo/{token}/v1/library/tags', $koboController->tags(...));
    $router->get('/kobo/{token}/{rest:.*}', $koboController->catchAll(...));
    $router->post('/kobo/{token}/{rest:.*}', $koboController->catchAll(...));

    $loginController = new LoginController($auth, $rememberMeCookie, $request, $twig, $secureCookies);
    $router->get('/login', $loginController->show(...));
    $router->post('/login', $loginController->submit(...));
    $router->get('/logout', new LogoutController($auth, $authContext));

    $remoteLoginController = new RemoteLoginController($remoteLogin, $authContext, $request, $twig);
    $router->get('/remote/login', $remoteLoginController->show(...));
    $router->get('/verify/{token}', $remoteLoginController->verify(...));
    $router->post('/ajax/verify-token', $remoteLoginController->pollStatus(...));

    $userController = new UserController($users, $hasher, $authContext, $request, $twig, $suggestions);
    $router->get('/admin/users', $userController->index(...));
    $router->get('/admin/users/new', $userController->newForm(...));
    $router->post('/admin/users/new', $userController->create(...));
    $router->get('/admin/users/{id}/edit', $userController->editForm(...));
    $router->post('/admin/users/{id}/edit', $userController->update(...));
    $router->post('/admin/users/{id}/kobo-token/generate', $userController->generateKoboToken(...));
    $router->post('/admin/users/{id}/delete', $userController->delete(...));

    $taskController = new TaskController($tasks, $authContext, $request, $twig);
    $router->get('/admin/tasks', $taskController->index(...));
    $router->post('/admin/tasks/enqueue', $taskController->enqueue(...));

    $diagnosticsController = new \App\Controller\Admin\DiagnosticsController(
        new \App\Admin\SystemDiagnostics(
            $connection->calibre(),
            $connection->app(),
            $config->resolvePath($config->getRequired('CALIBRE_LIBRARY_PATH')),
            $config->resolvePath($config->getRequired('APP_DATABASE_PATH')),
            $config->resolvePath('var/logs'),
        ),
        $authContext,
        $twig,
    );
    $router->get('/admin/diagnostics', $diagnosticsController->index(...));

    $response = $router->dispatch($request->method, $request->path);
} catch (HttpException $exception) {
    if ($exception->statusCode() === 401 && str_starts_with($request->path, '/kobo/')) {
        // Un appareil Kobo attend une réponse JSON, ni une redirection HTML ni un défi
        // Basic Auth — l'authentification passe uniquement par le token dans l'URL (§7.3).
        $response = Response::json(['error' => 'invalid_token'], 401);
    } elseif ($exception->statusCode() === 401 && str_starts_with($request->path, '/opds/')) {
        // Un client OPDS (liseuse) ne peut pas suivre une redirection HTML vers /login : il
        // lui faut un vrai défi HTTP Basic Auth pour redemander les identifiants (§5.5).
        $response = Response::text('Authentification requise.', 401)
            ->withHeader('WWW-Authenticate', 'Basic realm="Calibre-Web PHP OPDS"');
    } elseif ($exception->statusCode() === 401 && str_starts_with($request->path, '/api/')) {
        // Les endpoints JSON (auto-complétion…) répondent en JSON, pas par une redirection HTML.
        $response = Response::json(['error' => 'unauthorized'], 401);
    } elseif ($exception->statusCode() === 401 && !str_starts_with($request->path, '/ajax/')) {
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
