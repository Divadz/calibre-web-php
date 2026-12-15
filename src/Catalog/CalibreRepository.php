<?php

declare(strict_types=1);

namespace App\Catalog;

use DateTimeImmutable;
use PDO;

final class CalibreRepository
{
    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    /** @return list<BookFormat> Utilisé par OPDS pour lister les liens d'acquisition sans charger toute la fiche. */
    public function formatsForBook(int $bookId): array
    {
        return $this->loadFormats($bookId);
    }

    /**
     * Références légères (id, chemin, présence de couverture) pour les tâches de fond en batch
     * (§8.1) : pas de filtrage par utilisateur, un traitement de maintenance porte sur toute la
     * bibliothèque. $hasCover null = tous, true/false = filtrés sur la présence de couverture.
     *
     * @return list<array{id: int, path: string, hasCover: bool}>
     */
    public function listBookRefs(?bool $hasCover = null): array
    {
        $sql = 'SELECT id, path, has_cover FROM books';
        if ($hasCover !== null) {
            $sql .= ' WHERE has_cover = ' . ($hasCover ? '1' : '0');
        }
        $sql .= ' ORDER BY id';

        $statement = $this->connection->query($sql);
        if ($statement === false) {
            return [];
        }

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'path' => (string) $row['path'],
                'hasCover' => (bool) $row['has_cover'],
            ],
            $statement->fetchAll(),
        );
    }

    public function countVisible(CatalogFilter $filter): int
    {
        $fragment = $filter->sqlFragment();
        $statement = $this->connection->prepare("SELECT COUNT(*) FROM books WHERE ({$fragment['sql']})");
        $statement->execute($fragment['params']);

        return (int) $statement->fetchColumn();
    }

    /** @return list<BookSummary> Ajouts les plus récents d'abord (flux OPDS). */
    public function listRecent(int $limit, int $offset, CatalogFilter $filter): array
    {
        return $this->listBooks($limit, $offset, $filter, BookOrder::Recent);
    }

    /** @return list<BookSummary> */
    public function listBooks(int $limit, int $offset, CatalogFilter $filter, BookOrder $order): array
    {
        $fragment = $filter->sqlFragment();

        $statement = $this->connection->prepare(
            $this->summarySelect() . " WHERE ({$fragment['sql']}) GROUP BY books.id ORDER BY {$order->sql()} LIMIT ? OFFSET ?",
        );
        $statement->execute([...$fragment['params'], $limit, $offset]);

        return array_map($this->hydrateSummary(...), $statement->fetchAll());
    }

    public function countSearch(string $query, CatalogFilter $filter): int
    {
        $fragment = $filter->sqlFragment();
        $like = '%' . $query . '%';

        $statement = $this->connection->prepare(
            <<<SQL
            SELECT COUNT(*) FROM (
                SELECT books.id FROM books
                LEFT JOIN books_authors_link ON books_authors_link.book = books.id
                LEFT JOIN authors ON authors.id = books_authors_link.author
                LEFT JOIN books_series_link ON books_series_link.book = books.id
                LEFT JOIN series ON series.id = books_series_link.series
                LEFT JOIN books_tags_link ON books_tags_link.book = books.id
                LEFT JOIN tags ON tags.id = books_tags_link.tag
                WHERE ({$fragment['sql']})
                AND (books.title LIKE ? OR authors.name LIKE ? OR series.name LIKE ? OR tags.name LIKE ?)
                GROUP BY books.id
            )
            SQL,
        );
        $statement->execute([...$fragment['params'], $like, $like, $like, $like]);

        return (int) $statement->fetchColumn();
    }

    /** @return list<BookSummary> */
    public function search(string $query, int $limit, int $offset, CatalogFilter $filter, BookOrder $order = BookOrder::Recent): array
    {
        $fragment = $filter->sqlFragment();
        $like = '%' . $query . '%';

        $statement = $this->connection->prepare(
            $this->summarySelect() . <<<SQL

            LEFT JOIN books_tags_link search_tags_link ON search_tags_link.book = books.id
            LEFT JOIN tags search_tags ON search_tags.id = search_tags_link.tag
            WHERE ({$fragment['sql']})
            AND (books.title LIKE ? OR authors.name LIKE ? OR series.name LIKE ? OR search_tags.name LIKE ?)
            GROUP BY books.id
            ORDER BY {$order->sql()}
            LIMIT ? OFFSET ?
            SQL,
        );
        $statement->execute([...$fragment['params'], $like, $like, $like, $like, $limit, $offset]);

        return array_map($this->hydrateSummary(...), $statement->fetchAll());
    }

    /**
     * Nombre de livres visibles portant une valeur donnée d'une colonne perso normalisée (§7.1).
     * $columnId provient d'une colonne découverte (entier de confiance) : interpolation sûre.
     */
    public function countByCustomValue(int $columnId, string $value, CatalogFilter $filter): int
    {
        $link = 'books_custom_column_' . $columnId . '_link';
        $valueTable = 'custom_column_' . $columnId;
        $fragment = $filter->sqlFragment();

        $statement = $this->connection->prepare(
            "SELECT COUNT(DISTINCT books.id) FROM books "
            . "JOIN {$link} ccl ON ccl.book = books.id "
            . "JOIN {$valueTable} ccv ON ccv.id = ccl.value "
            . "WHERE ccv.value = ? AND ({$fragment['sql']})",
        );
        $statement->execute([$value, ...$fragment['params']]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Livres visibles portant une valeur donnée d'une colonne perso normalisée, en projection légère.
     *
     * @return list<BookSummary>
     */
    public function listByCustomValue(int $columnId, string $value, int $limit, int $offset, CatalogFilter $filter, BookOrder $order = BookOrder::Recent): array
    {
        $link = 'books_custom_column_' . $columnId . '_link';
        $valueTable = 'custom_column_' . $columnId;
        $fragment = $filter->sqlFragment();

        $statement = $this->connection->prepare(
            $this->summarySelect()
            . " JOIN {$link} ccl ON ccl.book = books.id"
            . " JOIN {$valueTable} ccv ON ccv.id = ccl.value"
            . " WHERE ccv.value = ? AND ({$fragment['sql']})"
            . " GROUP BY books.id ORDER BY {$order->sql()} LIMIT ? OFFSET ?",
        );
        $statement->execute([$value, ...$fragment['params'], $limit, $offset]);

        return array_map($this->hydrateSummary(...), $statement->fetchAll());
    }

    /**
     * Tous les livres visibles portant un tag (casse ignorée), triés pour un regroupement par série :
     * séries par nom, tomes par numéro dans la série, puis livres sans série (par titre) en dernier.
     * Pas de pagination : la vue regroupe tout (≈ 900 livres, projection légère).
     *
     * @return list<BookSummary>
     */
    public function listByTagForSeries(string $tag, CatalogFilter $filter): array
    {
        $fragment = $filter->sqlFragment();

        $statement = $this->connection->prepare(
            $this->summarySelect()
            . ' WHERE EXISTS (SELECT 1 FROM books_tags_link btl JOIN tags t ON t.id = btl.tag'
            . ' WHERE btl.book = books.id AND lower(t.name) = lower(?))'
            . " AND ({$fragment['sql']})"
            . ' GROUP BY books.id'
            . ' ORDER BY series.name IS NULL, series.name COLLATE NOCASE, books.series_index, books.sort COLLATE NOCASE, books.title COLLATE NOCASE',
        );
        $statement->execute([$tag, ...$fragment['params']]);

        return array_map($this->hydrateSummary(...), $statement->fetchAll());
    }

    public function findById(int $id, CatalogFilter $filter): ?Book
    {
        $fragment = $filter->sqlFragment();

        $statement = $this->connection->prepare($this->bookSelect() . " WHERE books.id = ? AND ({$fragment['sql']})");
        $statement->execute([$id, ...$fragment['params']]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrateBook($row);
    }

    /** Utilisé par la synchronisation Kobo (§7.3), qui identifie les livres par UUID Calibre. */
    public function findByUuid(string $uuid, CatalogFilter $filter): ?Book
    {
        $fragment = $filter->sqlFragment();

        $statement = $this->connection->prepare($this->bookSelect() . " WHERE books.uuid = ? AND ({$fragment['sql']})");
        $statement->execute([$uuid, ...$fragment['params']]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrateBook($row);
    }

    /**
     * Livres créés ou modifiés depuis $since, pour la synchro delta Kobo (§7.3). $since = null
     * signifie "toute la bibliothèque" (première synchronisation). Triés par date croissante
     * pour une pagination stable ; $limit borne la taille du lot (protocole Kobo : 100).
     *
     * @return list<Book>
     */
    public function listChangedSince(?DateTimeImmutable $since, int $limit, CatalogFilter $filter): array
    {
        $fragment = $filter->sqlFragment();
        $params = $fragment['params'];

        $sinceCondition = '1=1';
        if ($since !== null) {
            $sinceCondition = 'books.last_modified > ?';
            $params[] = $since->format(DATE_ATOM);
        }

        $statement = $this->connection->prepare(
            $this->bookSelect() . " WHERE ({$fragment['sql']}) AND ({$sinceCondition}) ORDER BY books.last_modified ASC LIMIT ?",
        );
        $statement->execute([...$params, $limit]);

        return array_map($this->hydrateBook(...), $statement->fetchAll());
    }

    private function bookSelect(): string
    {
        return <<<'SQL'
            SELECT books.id, books.title, books.sort AS title_sort, books.author_sort,
                   books.path, books.has_cover, books.uuid,
                   books.timestamp, books.pubdate, books.series_index, books.last_modified,
                   series.id AS series_id, series.name AS series_name,
                   publishers.name AS publisher_name,
                   ratings.rating AS rating
            FROM books
            LEFT JOIN books_series_link ON books_series_link.book = books.id
            LEFT JOIN series ON series.id = books_series_link.series
            LEFT JOIN books_publishers_link ON books_publishers_link.book = books.id
            LEFT JOIN publishers ON publishers.id = books_publishers_link.publisher
            LEFT JOIN books_ratings_link ON books_ratings_link.book = books.id
            LEFT JOIN ratings ON ratings.id = books_ratings_link.rating
            SQL;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateBook(array $row): Book
    {
        $id = (int) $row['id'];

        return new Book(
            id: $id,
            title: (string) $row['title'],
            authors: $this->loadAuthors($id),
            series: $row['series_id'] === null ? null : new Series((int) $row['series_id'], (string) $row['series_name']),
            seriesIndex: $row['series_id'] === null ? null : (float) $row['series_index'],
            publisher: $row['publisher_name'] === null ? null : (string) $row['publisher_name'],
            rating: $row['rating'] === null ? null : (int) $row['rating'],
            tags: $this->loadTags($id),
            languages: $this->loadLanguages($id),
            identifiers: $this->loadIdentifiers($id),
            comment: $this->loadComment($id),
            formats: $this->loadFormats($id),
            path: (string) $row['path'],
            hasCover: (bool) $row['has_cover'],
            uuid: (string) ($row['uuid'] ?? ''),
            timestamp: new DateTimeImmutable((string) $row['timestamp']),
            pubdate: $row['pubdate'] === null ? null : new DateTimeImmutable((string) $row['pubdate']),
            lastModified: new DateTimeImmutable((string) $row['last_modified']),
            titleSort: (string) ($row['title_sort'] ?? ''),
            authorSort: (string) ($row['author_sort'] ?? ''),
        );
    }

    private function summarySelect(): string
    {
        return <<<'SQL'
            SELECT books.id, books.title, books.path, books.has_cover, books.timestamp,
                   books.series_index, series.name AS series_name, ratings.rating AS rating,
                   GROUP_CONCAT(DISTINCT authors.name) AS author_names,
                   (SELECT GROUP_CONCAT(data.format || ':' || data.uncompressed_size) FROM data WHERE data.book = books.id) AS formats
            FROM books
            LEFT JOIN books_series_link ON books_series_link.book = books.id
            LEFT JOIN series ON series.id = books_series_link.series
            LEFT JOIN books_ratings_link ON books_ratings_link.book = books.id
            LEFT JOIN ratings ON ratings.id = books_ratings_link.rating
            LEFT JOIN books_authors_link ON books_authors_link.book = books.id
            LEFT JOIN authors ON authors.id = books_authors_link.author
            SQL;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateSummary(array $row): BookSummary
    {
        $formatSizes = self::parseFormats($row['formats'] ?? null);

        return new BookSummary(
            id: (int) $row['id'],
            title: (string) $row['title'],
            authorNames: $row['author_names'] === null ? [] : explode(',', (string) $row['author_names']),
            seriesName: $row['series_name'] === null ? null : (string) $row['series_name'],
            seriesIndex: $row['series_name'] === null ? null : (float) $row['series_index'],
            rating: $row['rating'] === null ? null : (int) $row['rating'],
            hasCover: (bool) $row['has_cover'],
            path: (string) $row['path'],
            timestamp: new DateTimeImmutable((string) $row['timestamp']),
            formats: array_keys($formatSizes),
            formatSizes: $formatSizes,
        );
    }

    /**
     * Décode la liste « FORMAT:taille,FORMAT:taille » de summarySelect().
     *
     * @return array<string, int> taille en octets par format (EPUB, PDF…), triée par format
     */
    private static function parseFormats(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $sizes = [];
        foreach (explode(',', (string) $value) as $entry) {
            [$format, $size] = array_pad(explode(':', $entry, 2), 2, '0');
            $sizes[strtoupper($format)] = (int) $size;
        }
        ksort($sizes);

        return $sizes;
    }

    /** @return list<Author> Ordre d'ajout à la fiche (algorithme complet basé sur author_sort différé, cf. §5.1). */
    private function loadAuthors(int $bookId): array
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
            SELECT authors.id, authors.name, authors.sort
            FROM books_authors_link
            JOIN authors ON authors.id = books_authors_link.author
            WHERE books_authors_link.book = ?
            ORDER BY books_authors_link.id
            SQL,
        );
        $statement->execute([$bookId]);

        return array_map(
            static fn (array $row): Author => new Author((int) $row['id'], (string) $row['name'], $row['sort'] === null ? null : (string) $row['sort']),
            $statement->fetchAll(),
        );
    }

    /** @return list<string> */
    private function loadTags(int $bookId): array
    {
        $statement = $this->connection->prepare(
            'SELECT tags.name FROM books_tags_link JOIN tags ON tags.id = books_tags_link.tag WHERE books_tags_link.book = ? ORDER BY tags.name',
        );
        $statement->execute([$bookId]);

        return array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function loadLanguages(int $bookId): array
    {
        $statement = $this->connection->prepare(
            'SELECT languages.lang_code FROM books_languages_link JOIN languages ON languages.id = books_languages_link.lang_code WHERE books_languages_link.book = ? ORDER BY books_languages_link.item_order',
        );
        $statement->execute([$bookId]);

        return array_map(strval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<Identifier> */
    private function loadIdentifiers(int $bookId): array
    {
        $statement = $this->connection->prepare('SELECT type, val FROM identifiers WHERE book = ? ORDER BY type');
        $statement->execute([$bookId]);

        return array_map(
            static fn (array $row): Identifier => new Identifier((string) $row['type'], (string) $row['val']),
            $statement->fetchAll(),
        );
    }

    private function loadComment(int $bookId): ?string
    {
        $statement = $this->connection->prepare('SELECT text FROM comments WHERE book = ?');
        $statement->execute([$bookId]);
        $text = $statement->fetchColumn();

        return $text === false ? null : (string) $text;
    }

    /** @return list<BookFormat> */
    private function loadFormats(int $bookId): array
    {
        $statement = $this->connection->prepare(
            'SELECT format, uncompressed_size, name FROM data WHERE book = ? ORDER BY format',
        );
        $statement->execute([$bookId]);

        return array_map(
            static fn (array $row): BookFormat => new BookFormat(
                (string) $row['format'],
                (int) $row['uncompressed_size'],
                (string) $row['name'],
            ),
            $statement->fetchAll(),
        );
    }
}
