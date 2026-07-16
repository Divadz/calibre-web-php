<?php

declare(strict_types=1);

use App\Config\Config;
use App\Database\Connection;
use App\Database\Migrator;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
$config = Config::fromEnvFile($projectRoot);
$connection = new Connection($config);

$migrator = new Migrator($connection->app(), $config->resolvePath('database/migrations'));
$applied = $migrator->migrate();

if ($applied === []) {
    fwrite(STDOUT, "Aucune nouvelle migration à appliquer.\n");
    exit(0);
}

foreach ($applied as $migration) {
    fwrite(STDOUT, "Appliquée : {$migration}\n");
}
