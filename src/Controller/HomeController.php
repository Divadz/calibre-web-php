<?php

declare(strict_types=1);

namespace App\Controller;

use App\Database\Connection;
use App\Http\Response;
use PDO;
use Twig\Environment;

/**
 * Page de vérification du Lot 0 : confirme que les deux bases sont accessibles et que le
 * rendu Twig fonctionne. Sera remplacée par le vrai catalogue au Lot 2.
 */
final class HomeController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Environment $twig,
    ) {
    }

    public function __invoke(): Response
    {
        $bookCount = $this->countBooks();
        $migrations = $this->appliedMigrations();

        $html = $this->twig->render('home.twig', [
            'bookCount' => $bookCount,
            'migrations' => $migrations,
            'phpVersion' => PHP_VERSION,
        ]);

        return Response::html($html);
    }

    private function countBooks(): ?int
    {
        try {
            $statement = $this->connection->calibre()->query('SELECT COUNT(*) FROM books');

            return $statement === false ? null : (int) $statement->fetchColumn();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function appliedMigrations(): array
    {
        try {
            $statement = $this->connection->app()->query(
                'SELECT version FROM schema_migrations ORDER BY version',
            );

            return $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            return [];
        }
    }
}
