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
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CoverService;
use App\Config\Config;
use App\Database\Connection;
use App\Logging\LoggerFactory;
use App\Task\Handler\CleanupHandler;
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
    $config->resolvePath('var/cache/covers'),
    $config->resolvePath('public/assets/img/generic_cover.jpg'),
);
$books = new CalibreRepository($connection->calibre());
$writer = new CalibreWriter($connection->calibre(), $libraryDirectory);
$tasks = new TaskRepository($connection->app());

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
    ],
    $logger,
);

$maxPerTick = (int) ($config->get('WORKER_MAX_TASKS_PER_TICK', '20') ?? '20');
$processed = $runner->run($maxPerTick);

$logger->debug('worker tick terminé', ['processed' => $processed]);
