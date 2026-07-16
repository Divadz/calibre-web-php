<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;
use RuntimeException;

/**
 * Fournit les deux connexions SQLite du projet, ouvertes séparément (pas d'ATTACH DATABASE,
 * cf. cahier des charges §4.2 — MySQL/attach cross-base non retenu).
 */
final class Connection
{
    private ?PDO $calibre = null;

    private ?PDO $app = null;

    public function __construct(private readonly Config $config)
    {
    }

    /** Connexion à la bibliothèque Calibre (metadata.db), en lecture/écriture partagée avec Calibre Desktop. */
    public function calibre(): PDO
    {
        return $this->calibre ??= $this->registerCalibreFunctions($this->open(
            $this->config->resolvePath($this->config->getRequired('CALIBRE_LIBRARY_PATH')),
        ));
    }

    /**
     * Enregistre les fonctions SQLite custom attendues par les triggers de metadata.db
     * ({@see CalibreFunctions}). Indispensable avant tout INSERT/UPDATE sur `books`/`series` ;
     * inoffensif pour la lecture seule (les triggers ne se déclenchent que sur écriture).
     */
    private function registerCalibreFunctions(PDO $pdo): PDO
    {
        $pdo->sqliteCreateFunction('title_sort', CalibreFunctions::titleSort(...), 1);
        $pdo->sqliteCreateFunction('uuid4', CalibreFunctions::uuid4(...), 0);

        return $pdo;
    }

    /** Connexion à la base applicative (app.db) : comptes, sessions, task_queue, etc. */
    public function app(): PDO
    {
        return $this->app ??= $this->open(
            $this->config->resolvePath($this->config->getRequired('APP_DATABASE_PATH')),
        );
    }

    private function open(string $path): PDO
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Impossible de créer le répertoire pour la base : {$directory}");
        }

        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Écriture concurrente SQLite documentée comme limitation connue (§4.2) :
        // WAL améliore la concurrence lecture/écriture, busy_timeout évite un échec immédiat sur verrou.
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }
}
