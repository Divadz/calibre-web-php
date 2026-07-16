<?php

declare(strict_types=1);

namespace App\Logging;

use App\Config\Config;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;

/**
 * Rotation de logs par écriture fichier (§8.4 du cahier des charges), en remplacement du
 * RotatingFileHandler Python.
 */
final class LoggerFactory
{
    public static function create(Config $config, string $channel = 'app'): Logger
    {
        $logger = new Logger($channel);

        $logDirectory = $config->resolvePath('var/logs');
        if (!is_dir($logDirectory)) {
            mkdir($logDirectory, 0775, true);
        }

        $level = $config->isDebug() ? Level::Debug : Level::Info;
        $handler = new RotatingFileHandler($logDirectory . '/app.log', 14, $level);
        $logger->pushHandler($handler);

        return $logger;
    }
}
