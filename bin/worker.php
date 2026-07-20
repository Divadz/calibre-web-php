<?php

declare(strict_types=1);

/**
 * Worker des tâches de fond (cahier des charges §4.3/§8.1), invoqué par crontab :
 *   * * * * * /usr/bin/php8.5-cli /chemin/absolu/bin/worker.php
 *
 * Draine la file task_queue via {@see App\Task\TaskRunner} et les handlers du Lot 5
 * (nettoyage, backfill de couvertures, génération de vignettes). Borné par lot pour rester
 * dans la fenêtre du cron.
 */

use App\Auth\RemoteAuthTokenRepository;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CoverService;
use App\Config\Config;
use App\Conversion\CloudConvertProvider;
use App\Conversion\ConversionProviderRegistry;
use App\Conversion\CurlHttpClient;
use App\Conversion\KepubifyProvider;
use App\Database\Connection;
use App\Logging\LoggerFactory;
use App\Mail\MailerService;
use App\Task\Handler\CleanupHandler;
use App\Task\Handler\ConvertHandler;
use App\Task\Handler\CoverBackfillHandler;
use App\Task\Handler\ThumbnailBatchHandler;
use App\Task\TaskRepository;
use App\Task\TaskRunner;
use App\Upload\MetadataExtractorRegistry;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
$config = Config::fromEnvFile($projectRoot);
date_default_timezone_set($config->get('APP_TIMEZONE', 'UTC') ?? 'UTC');

$logger = LoggerFactory::create($config, 'worker');
$connection = new Connection($config);

$libraryDirectory = dirname($config->resolvePath($config->getRequired('CALIBRE_LIBRARY_PATH')));
$covers = new CoverService(
    $libraryDirectory,
    // Même dossier que le web (servi statiquement, cf. index.php) : les vignettes pré-générées
    // par la tâche « thumbnails » sont ensuite livrées par Apache sans passer par PHP.
    $config->resolvePath('public/assets/covers'),
    $config->resolvePath('public/assets/img/generic_cover.jpg'),
);
$books = new CalibreRepository($connection->calibre());
$writer = new CalibreWriter($connection->calibre(), $libraryDirectory);
$tasks = new TaskRepository($connection->app());

// Moteurs de conversion (§8.x) : seuls ceux réellement configurés sont enregistrés. KEPUB via le
// binaire kepubify auto-hébergé (GOMAXPROCS=1) ; AZW3 via l'API CloudConvert (Calibre hors quota).
$conversionTemp = $config->resolvePath('var/tmp/conversions');
$providers = [];
$kepubifyBinary = $config->get('KEPUBIFY_BINARY_PATH');
if ($kepubifyBinary !== null && $kepubifyBinary !== '' && is_file($config->resolvePath($kepubifyBinary))) {
    $providers[] = new KepubifyProvider($config->resolvePath($kepubifyBinary), $conversionTemp);
}
$cloudConvertKey = $config->get('CLOUDCONVERT_API_KEY', '') ?? '';
if ($cloudConvertKey !== '') {
    $cloudConvertBaseUrl = $config->getBool('CLOUDCONVERT_SANDBOX')
        ? 'https://api.sandbox.cloudconvert.com/v2'
        : 'https://api.cloudconvert.com/v2';
    $providers[] = new CloudConvertProvider(new CurlHttpClient(), $cloudConvertKey, $conversionTemp, $cloudConvertBaseUrl);
}

$mailer = new MailerService(
    $config->get('MAIL_HOST'),
    $config->get('MAIL_PORT') !== null ? (int) $config->get('MAIL_PORT') : null,
    $config->get('MAIL_USERNAME'),
    $config->get('MAIL_PASSWORD'),
    $config->get('MAIL_ENCRYPTION', 'tls') ?? 'tls',
    $config->get('MAIL_FROM_ADDRESS', 'no-reply@example.test') ?? 'no-reply@example.test',
    $config->get('MAIL_FROM_NAME', 'Calibre-Web PHP') ?? 'Calibre-Web PHP',
);

$runner = new TaskRunner(
    $tasks,
    [
        new CleanupHandler(
            new SessionRepository($connection->app()),
            new RemoteAuthTokenRepository($connection->app()),
            $tasks,
        ),
        new CoverBackfillHandler($books, MetadataExtractorRegistry::default(), $covers, $writer, $libraryDirectory),
        new ThumbnailBatchHandler($books, $covers),
        new ConvertHandler(
            $books,
            $writer,
            new ConversionProviderRegistry($providers),
            $libraryDirectory,
            $mailer,
            new UserRepository($connection->app()),
        ),
    ],
    $logger,
);

$maxPerTick = (int) ($config->get('WORKER_MAX_TASKS_PER_TICK', '20') ?? '20');
$processed = $runner->run($maxPerTick);

$logger->debug('worker tick terminé', ['processed' => $processed]);
