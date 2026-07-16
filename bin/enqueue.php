<?php

declare(strict_types=1);

/**
 * Met une tâche de fond en file (cahier des charges §8.1). Sert à la fois au cron (planification
 * des tâches récurrentes) et au débogage manuel :
 *   /usr/bin/php8.5-cli bin/enqueue.php cleanup
 *   /usr/bin/php8.5-cli bin/enqueue.php cover-backfill '{"limit":500}'
 *   /usr/bin/php8.5-cli bin/enqueue.php thumbnails
 *   /usr/bin/php8.5-cli bin/enqueue.php convert '{"book_id":2,"to_format":"KEPUB","provider":"kepubify"}'
 *
 * Exemple de planification crontab (worker toutes les minutes, tâches récurrentes plus espacées) :
 *   * * * * *   /usr/bin/php8.5-cli /abs/bin/worker.php
 *   15 3 * * *  /usr/bin/php8.5-cli /abs/bin/enqueue.php cleanup
 *   30 3 * * 0  /usr/bin/php8.5-cli /abs/bin/enqueue.php thumbnails
 */

use App\Config\Config;
use App\Database\Connection;
use App\Task\TaskRepository;

require dirname(__DIR__) . '/vendor/autoload.php';

$type = $argv[1] ?? '';
$allowed = ['cleanup', 'cover-backfill', 'thumbnails', 'convert'];

if (!in_array($type, $allowed, true)) {
    fwrite(STDERR, "Usage : php bin/enqueue.php <type> [payload-json]\n");
    fwrite(STDERR, 'Types : ' . implode(', ', $allowed) . "\n");
    exit(1);
}

$payload = [];
if (isset($argv[2]) && $argv[2] !== '') {
    $decoded = json_decode($argv[2], true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "Payload JSON invalide.\n");
        exit(1);
    }
    $payload = $decoded;
}

$config = Config::fromEnvFile(dirname(__DIR__));
$tasks = new TaskRepository((new Connection($config))->app());
$id = $tasks->enqueue($type, $payload);

fwrite(STDOUT, "Tâche '{$type}' mise en file (id {$id}).\n");
