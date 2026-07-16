<?php

declare(strict_types=1);

/**
 * Point d'entrée du worker de tâches de fond, destiné à être invoqué par crontab :
 *   * * * * * /usr/bin/php8.5-cli /chemin/absolu/bin/worker.php
 *
 * Squelette pour le Lot 0 (§4.3 du cahier des charges) : consomme la file task_queue
 * s'il y a des tâches en attente, mais aucun type de tâche réel n'est encore implémenté
 * (ce sera fait au Lot 5, conversion/vignettes/backup).
 */

use App\Config\Config;
use App\Database\Connection;
use App\Logging\LoggerFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
$config = Config::fromEnvFile($projectRoot);
$logger = LoggerFactory::create($config, 'worker');

$connection = new Connection($config);
$pdo = $connection->app();

$statement = $pdo->query("SELECT id, type FROM task_queue WHERE status = 'waiting' ORDER BY id LIMIT 10");
$pending = $statement === false ? [] : $statement->fetchAll();

if ($pending === []) {
    $logger->debug('worker tick : aucune tâche en attente');
    exit(0);
}

$logger->info('worker tick : tâches en attente détectées, aucun exécuteur encore branché (Lot 5)', [
    'count' => count($pending),
    'types' => array_column($pending, 'type'),
]);
