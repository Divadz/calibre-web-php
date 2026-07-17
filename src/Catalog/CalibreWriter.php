<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Database\CalibreFunctions;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Chemin d'écriture de la bibliothèque Calibre (cahier des charges §5.6) : création à l'upload,
 * édition des métadonnées standard, suppression. Frontière impure (écritures SQLite + système de
 * fichiers). S'appuie sur les triggers de metadata.db pour `sort`/`uuid` (via {@see CalibreFunctions},
 * enregistrées sur la connexion) et pour la cascade de suppression des liens.
 *
 * Hors périmètre MVP (reporté, §5.6) : colonnes personnalisées, fusion de fiches, édition en masse,
 * et le renommage en cascade des dossiers physiques lors d'un changement de titre/auteur — l'édition
 * ne touche que la base, jamais les fichiers déjà déposés.
 */
final class CalibreWriter
{
    private const MAX_SEGMENT_LENGTH = 40;

    public function __construct(
        private readonly PDO $connection,
        private readonly string $libraryDirectory,
    ) {
    }

    /**
     * Crée un livre à partir d'un fichier uploadé et de ses métadonnées, et retourne son id.
     * $sourceFilePath doit exister ; il est copié dans l'arborescence de la bibliothèque.
     * $coverData (octets d'une image) est optionnel et écrit en cover.jpg.
     */
    public function create(BookMetadata $meta, string $sourceFilePath, string $format, ?string $coverData = null): int
    {
        if (!is_file($sourceFilePath)) {
            throw new RuntimeException("Fichier source introuvable : {$sourceFilePath}");
        }

        $format = strtoupper($format);
        $now = new DateTimeImmutable();
        $timestamp = $now->format('Y-m-d H:i:sP');
        $pubdate = ($meta->pubdate ?? $now)->format('Y-m-d H:i:sP');
        $firstAuthor = $meta->authors[0];

        $this->connection->beginTransaction();
        try {
            $insert = $this->connection->prepare(
                <<<'SQL'
                INSERT INTO books (title, author_sort, timestamp, pubdate, last_modified, series_index, path, has_cover)
                VALUES (:title, :author_sort, :timestamp, :pubdate, :last_modified, :series_index, '', 0)
                SQL,
            );
            $insert->execute([
                'title' => $meta->title,
                'author_sort' => CalibreFunctions::authorSort($firstAuthor),
                'timestamp' => $timestamp,
                'pubdate' => $pubdate,
                'last_modified' => $timestamp,
                'series_index' => $meta->seriesIndex,
            ]);
            $bookId = (int) $this->connection->lastInsertId();

            $path = $this->sanitizeSegment($firstAuthor) . '/' . $this->sanitizeSegment($meta->title) . " ({$bookId})";
            $this->connection->prepare('UPDATE books SET path = ? WHERE id = ?')->execute([$path, $bookId]);

            $this->syncAllMetadata($bookId, $meta);

            $fileBase = $this->sanitizeSegment($meta->title . ' - ' . $firstAuthor);
            $this->connection->prepare(
                'INSERT INTO data (book, format, uncompressed_size, name) VALUES (?, ?, ?, ?)',
            )->execute([$bookId, $format, filesize($sourceFilePath) ?: 0, $fileBase]);

            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }

        // Système de fichiers hors transaction : en cas d'échec, on compense en supprimant le livre.
        try {
            $bookDir = $this->bookDirectory($path);
            $this->ensureDirectory($bookDir);
            if (!copy($sourceFilePath, $bookDir . '/' . $fileBase . '.' . strtolower($format))) {
                throw new RuntimeException('Échec de la copie du fichier dans la bibliothèque.');
            }

            if ($coverData !== null && $this->writeCover($bookDir, $coverData)) {
                $this->connection->prepare('UPDATE books SET has_cover = 1 WHERE id = ?')->execute([$bookId]);
            }
        } catch (Throwable $exception) {
            $this->delete($bookId);
            throw $exception;
        }

        return $bookId;
    }

    /**
     * Ajoute (ou remplace) un format à un livre existant à partir d'un fichier déjà produit
     * (conversion KEPUB/AZW3, §8.x). Copie le fichier dans le dossier du livre sous le nom de
     * base partagé par ses autres formats, puis enregistre la ligne `data`. Le fichier est écrit
     * avant la transaction : en cas d'échec SQL, il est nettoyé (compensation).
     */
    public function addFormat(int $bookId, string $sourceFilePath, string $format): void
    {
        if (!is_file($sourceFilePath)) {
            throw new RuntimeException("Fichier source introuvable : {$sourceFilePath}");
        }

        $format = strtoupper($format);
        $path = $this->bookPath($bookId);
        if ($path === null || $path === '') {
            throw new RuntimeException("Livre introuvable : {$bookId}");
        }

        $base = $this->formatBaseName($bookId);
        $size = filesize($sourceFilePath) ?: 0;
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:sP');

        $bookDir = $this->bookDirectory($path);
        $this->ensureDirectory($bookDir);
        $destination = $bookDir . '/' . $base . FormatExtensions::forFormat($format);
        if (!copy($sourceFilePath, $destination)) {
            throw new RuntimeException('Échec de la copie du format converti dans la bibliothèque.');
        }

        $this->connection->beginTransaction();
        try {
            // data a une contrainte UNIQUE(book, format) : on remplace un format homonyme éventuel.
            $this->connection->prepare('DELETE FROM data WHERE book = ? AND format = ?')->execute([$bookId, $format]);
            $this->connection->prepare('INSERT INTO data (book, format, uncompressed_size, name) VALUES (?, ?, ?, ?)')
                ->execute([$bookId, $format, $size, $base]);
            $this->connection->prepare('UPDATE books SET last_modified = ? WHERE id = ?')->execute([$now, $bookId]);
            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollBack();
            @unlink($destination);
            throw $exception;
        }
    }

    /**
     * Nom de fichier de base d'un livre (sans extension), partagé par tous ses formats comme le
     * fait Calibre. On reprend celui d'un format existant ; à défaut on le recompose « titre - auteur ».
     */
    private function formatBaseName(int $bookId): string
    {
        $existing = $this->connection->prepare('SELECT name FROM data WHERE book = ? LIMIT 1');
        $existing->execute([$bookId]);
        $name = $existing->fetchColumn();
        if ($name !== false && (string) $name !== '') {
            return (string) $name;
        }

        $statement = $this->connection->prepare(
            <<<'SQL'
            SELECT books.title, authors.name AS author
            FROM books
            LEFT JOIN books_authors_link ON books_authors_link.book = books.id
            LEFT JOIN authors ON authors.id = books_authors_link.author
            WHERE books.id = ?
            ORDER BY books_authors_link.id
            LIMIT 1
            SQL,
        );
        $statement->execute([$bookId]);
        $row = $statement->fetch();

        $title = (string) ($row['title'] ?? 'Unknown');
        $author = (string) ($row['author'] ?? 'Unknown');

        return $this->sanitizeSegment($title . ' - ' . $author);
    }

    /**
     * Synchronise les valeurs d'une colonne perso normalisée multi-valeurs (« étagère », §7.1) pour
     * un livre : purge ses liens, (re)crée les valeurs manquantes puis les liens, et nettoie les
     * valeurs devenues orphelines (comme Calibre pour les tags). Respecte les triggers fkc_insert de
     * la table de liaison (la valeur doit exister avant le lien). $column provient d'une colonne
     * découverte (id entier de confiance) : noms de tables sûrs.
     *
     * @param list<string> $values
     */
    public function syncCustomColumnValues(CustomColumn $column, int $bookId, array $values): void
    {
        $values = $this->normalizeValues($values);
        $valueTable = $column->valueTable();
        $linkTable = $column->linkTable();

        $this->connection->beginTransaction();
        try {
            $previous = $this->connection->prepare("SELECT value FROM {$linkTable} WHERE book = ?");
            $previous->execute([$bookId]);
            $previousValueIds = array_map(intval(...), $previous->fetchAll(PDO::FETCH_COLUMN));

            $this->connection->prepare("DELETE FROM {$linkTable} WHERE book = ?")->execute([$bookId]);

            foreach ($values as $value) {
                $valueId = $this->findOrCreateCustomValue($valueTable, $value);
                $this->connection->prepare("INSERT INTO {$linkTable} (book, value) VALUES (?, ?)")
                    ->execute([$bookId, $valueId]);
            }

            // Valeurs qui ne sont plus référencées par aucun livre : supprimées (le trigger
            // fkc_delete de la table de valeurs nettoie d'éventuels liens résiduels).
            foreach ($previousValueIds as $valueId) {
                $count = $this->connection->prepare("SELECT COUNT(*) FROM {$linkTable} WHERE value = ?");
                $count->execute([$valueId]);
                if ((int) $count->fetchColumn() === 0) {
                    $this->connection->prepare("DELETE FROM {$valueTable} WHERE id = ?")->execute([$valueId]);
                }
            }

            $this->connection->prepare('UPDATE books SET last_modified = ? WHERE id = ?')
                ->execute([(new DateTimeImmutable())->format('Y-m-d H:i:sP'), $bookId]);

            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    private function findOrCreateCustomValue(string $valueTable, string $value): int
    {
        $select = $this->connection->prepare("SELECT id FROM {$valueTable} WHERE value = ?");
        $select->execute([$value]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        // La table de valeurs a une colonne `link TEXT NOT NULL DEFAULT ''` (renseignée par Calibre).
        $this->connection->prepare("INSERT INTO {$valueTable} (value) VALUES (?)")->execute([$value]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Trim, retrait des vides, dédoublonnage insensible à la casse (la table de valeurs a une
     * contrainte UNIQUE(value) COLLATE NOCASE).
     *
     * @param list<string> $values
     * @return list<string>
     */
    private function normalizeValues(array $values): array
    {
        $seen = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            $key = mb_strtolower($value);
            if (!isset($seen[$key])) {
                $seen[$key] = $value;
            }
        }

        return array_values($seen);
    }

    /** Positionne le drapeau has_cover (utilisé par le backfill de couvertures, §8.1). */
    public function setHasCover(int $bookId, bool $hasCover): void
    {
        $this->connection->prepare('UPDATE books SET has_cover = ? WHERE id = ?')
            ->execute([$hasCover ? 1 : 0, $bookId]);
    }

    /**
     * Met à jour les métadonnées standard d'un livre existant. Ne touche pas au système de
     * fichiers (le dossier physique et les fichiers de format restent inchangés — MVP).
     */
    public function updateMetadata(int $bookId, BookMetadata $meta): void
    {
        $oldLinks = $this->collectLinkedEntityIds($bookId);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:sP');
        $pubdate = $meta->pubdate?->format('Y-m-d H:i:sP');

        $this->connection->beginTransaction();
        try {
            $update = $this->connection->prepare(
                <<<'SQL'
                UPDATE books
                SET title = :title,
                    author_sort = :author_sort,
                    series_index = :series_index,
                    last_modified = :last_modified,
                    pubdate = COALESCE(:pubdate, pubdate)
                WHERE id = :id
                SQL,
            );
            $update->execute([
                'title' => $meta->title,
                // author_sort n'est régi par aucun trigger : la valeur saisie (ou le calcul par
                // défaut) est écrite directement.
                'author_sort' => $meta->authorSort ?? CalibreFunctions::authorSort($meta->authors[0]),
                'series_index' => $meta->seriesIndex,
                'last_modified' => $now,
                'pubdate' => $pubdate,
                'id' => $bookId,
            ]);

            // Tri du titre (books.sort) : le trigger books_update_trg vient de le recalculer via
            // title_sort() SI le titre a changé. On le fixe ensuite dans un UPDATE qui ne touche PAS
            // au titre — sa condition OLD.title <> NEW.title est alors fausse, donc le trigger ne
            // l'écrase pas. Permet de conserver une clé de tri saisie manuellement (§5.6).
            $titleSort = $meta->titleSort ?? CalibreFunctions::titleSort($meta->title);
            $this->connection->prepare('UPDATE books SET sort = ? WHERE id = ?')->execute([$titleSort, $bookId]);

            $this->syncAllMetadata($bookId, $meta);
            $this->cleanupOrphans($oldLinks);

            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Supprime un livre : ligne `books` (le trigger books_delete_trg efface en cascade liens,
     * data, comments, identifiers), puis nettoyage des entités devenues orphelines et du dossier
     * physique. Le nettoyage des liens applicatifs (app.db : étagères, statut lu…) est à faire par
     * l'appelant — ces fonctionnalités n'existent pas encore (§5.6).
     */
    public function delete(int $bookId): void
    {
        $path = $this->bookPath($bookId);
        $links = $this->collectLinkedEntityIds($bookId);

        $this->connection->beginTransaction();
        try {
            $this->connection->prepare('DELETE FROM books WHERE id = ?')->execute([$bookId]);
            $this->cleanupOrphans($links);
            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }

        if ($path !== null && $path !== '') {
            $this->removeDirectory($this->bookDirectory($path));
        }
    }

    private function syncAllMetadata(int $bookId, BookMetadata $meta): void
    {
        $this->syncMultiLink($bookId, $meta->authors, 'authors', 'books_authors_link', 'author', withSort: true);
        $this->syncMultiLink($bookId, $meta->tags, 'tags', 'books_tags_link', 'tag', withSort: false);
        $this->syncLanguages($bookId, $meta->languages);
        $this->syncSeries($bookId, $meta->series);
        $this->syncPublisher($bookId, $meta->publisher);
        $this->syncRating($bookId, $meta->rating);
        $this->syncComment($bookId, $meta->comment);
        $this->syncIdentifiers($bookId, $meta->identifiers);
    }

    /**
     * Synchronise une relation many-to-many via une table de noms (authors/tags) : purge les liens
     * du livre puis recrée un lien par valeur (l'entité est créée si absente).
     *
     * @param list<string> $names
     */
    private function syncMultiLink(int $bookId, array $names, string $entityTable, string $linkTable, string $linkColumn, bool $withSort): void
    {
        $this->connection->prepare("DELETE FROM {$linkTable} WHERE book = ?")->execute([$bookId]);

        foreach ($names as $name) {
            $entityId = $this->findOrCreateNamed($entityTable, $name, $withSort);
            $this->connection->prepare("INSERT INTO {$linkTable} (book, {$linkColumn}) VALUES (?, ?)")
                ->execute([$bookId, $entityId]);
        }
    }

    /** @param list<string> $languages Codes ISO 639-2. */
    private function syncLanguages(int $bookId, array $languages): void
    {
        $this->connection->prepare('DELETE FROM books_languages_link WHERE book = ?')->execute([$bookId]);

        $order = 0;
        foreach ($languages as $code) {
            $languageId = $this->findOrCreateLanguage($code);
            $this->connection->prepare(
                'INSERT INTO books_languages_link (book, lang_code, item_order) VALUES (?, ?, ?)',
            )->execute([$bookId, $languageId, $order++]);
        }
    }

    private function syncSeries(int $bookId, ?string $series): void
    {
        $this->connection->prepare('DELETE FROM books_series_link WHERE book = ?')->execute([$bookId]);

        if ($series !== null) {
            $seriesId = $this->findOrCreateNamed('series', $series, withSort: true);
            $this->connection->prepare('INSERT INTO books_series_link (book, series) VALUES (?, ?)')
                ->execute([$bookId, $seriesId]);
        }
    }

    private function syncPublisher(int $bookId, ?string $publisher): void
    {
        $this->connection->prepare('DELETE FROM books_publishers_link WHERE book = ?')->execute([$bookId]);

        if ($publisher !== null) {
            $publisherId = $this->findOrCreateNamed('publishers', $publisher, withSort: true);
            $this->connection->prepare('INSERT INTO books_publishers_link (book, publisher) VALUES (?, ?)')
                ->execute([$bookId, $publisherId]);
        }
    }

    private function syncRating(int $bookId, ?int $rating): void
    {
        $this->connection->prepare('DELETE FROM books_ratings_link WHERE book = ?')->execute([$bookId]);

        // Calibre ne relie pas de note nulle (0 = « pas de note »).
        if ($rating !== null && $rating > 0) {
            $ratingId = $this->findOrCreateRating($rating);
            $this->connection->prepare('INSERT INTO books_ratings_link (book, rating) VALUES (?, ?)')
                ->execute([$bookId, $ratingId]);
        }
    }

    private function syncComment(int $bookId, ?string $comment): void
    {
        $this->connection->prepare('DELETE FROM comments WHERE book = ?')->execute([$bookId]);

        if ($comment !== null) {
            $this->connection->prepare('INSERT INTO comments (book, text) VALUES (?, ?)')->execute([$bookId, $comment]);
        }
    }

    /** @param list<Identifier> $identifiers */
    private function syncIdentifiers(int $bookId, array $identifiers): void
    {
        $this->connection->prepare('DELETE FROM identifiers WHERE book = ?')->execute([$bookId]);

        foreach ($identifiers as $identifier) {
            $this->connection->prepare('INSERT INTO identifiers (book, type, val) VALUES (?, ?, ?)')
                ->execute([$bookId, $identifier->type, $identifier->value]);
        }
    }

    /** authors/tags/series/publishers : recherche par nom (UNIQUE), création sinon. */
    private function findOrCreateNamed(string $table, string $name, bool $withSort): int
    {
        $select = $this->connection->prepare("SELECT id FROM {$table} WHERE name = ?");
        $select->execute([$name]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        if (!$withSort) {
            $this->connection->prepare("INSERT INTO {$table} (name) VALUES (?)")->execute([$name]);

            return (int) $this->connection->lastInsertId();
        }

        // authors : sort inversé ; series : sort renseigné par trigger (valeur initiale ignorée) ;
        // publishers : pas de trigger, on fixe sort = name comme Calibre.
        $sort = $table === 'authors' ? CalibreFunctions::authorSort($name) : $name;
        $this->connection->prepare("INSERT INTO {$table} (name, sort) VALUES (?, ?)")->execute([$name, $sort]);

        return (int) $this->connection->lastInsertId();
    }

    private function findOrCreateLanguage(string $code): int
    {
        $select = $this->connection->prepare('SELECT id FROM languages WHERE lang_code = ?');
        $select->execute([$code]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $this->connection->prepare('INSERT INTO languages (lang_code) VALUES (?)')->execute([$code]);

        return (int) $this->connection->lastInsertId();
    }

    private function findOrCreateRating(int $rating): int
    {
        $select = $this->connection->prepare('SELECT id FROM ratings WHERE rating = ?');
        $select->execute([$rating]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $this->connection->prepare('INSERT INTO ratings (rating) VALUES (?)')->execute([$rating]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Ids des entités partagées liées à un livre, capturés avant purge/suppression pour un
     * nettoyage ciblé des orphelines ensuite.
     *
     * @return array{authors: list<int>, tags: list<int>, series: list<int>, publishers: list<int>}
     */
    private function collectLinkedEntityIds(int $bookId): array
    {
        return [
            'authors' => $this->linkedIds('books_authors_link', 'author', $bookId),
            'tags' => $this->linkedIds('books_tags_link', 'tag', $bookId),
            'series' => $this->linkedIds('books_series_link', 'series', $bookId),
            'publishers' => $this->linkedIds('books_publishers_link', 'publisher', $bookId),
        ];
    }

    /** @return list<int> */
    private function linkedIds(string $linkTable, string $column, int $bookId): array
    {
        $statement = $this->connection->prepare("SELECT {$column} FROM {$linkTable} WHERE book = ?");
        $statement->execute([$bookId]);

        return array_map(intval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Supprime les entités partagées qui ne sont plus référencées par aucun livre (comme Calibre),
     * en préservant le catalogue de bruit. Sûr vis-à-vis des triggers fkc_delete_on_* (count = 0).
     *
     * @param array{authors: list<int>, tags: list<int>, series: list<int>, publishers: list<int>} $links
     */
    private function cleanupOrphans(array $links): void
    {
        $this->deleteOrphans('authors', 'books_authors_link', 'author', $links['authors']);
        $this->deleteOrphans('tags', 'books_tags_link', 'tag', $links['tags']);
        $this->deleteOrphans('series', 'books_series_link', 'series', $links['series']);
        $this->deleteOrphans('publishers', 'books_publishers_link', 'publisher', $links['publishers']);
    }

    /** @param list<int> $ids */
    private function deleteOrphans(string $entityTable, string $linkTable, string $column, array $ids): void
    {
        foreach ($ids as $id) {
            $count = $this->connection->prepare("SELECT COUNT(*) FROM {$linkTable} WHERE {$column} = ?");
            $count->execute([$id]);
            if ((int) $count->fetchColumn() === 0) {
                $this->connection->prepare("DELETE FROM {$entityTable} WHERE id = ?")->execute([$id]);
            }
        }
    }

    private function bookPath(int $bookId): ?string
    {
        $statement = $this->connection->prepare('SELECT path FROM books WHERE id = ?');
        $statement->execute([$bookId]);
        $path = $statement->fetchColumn();

        return $path === false ? null : (string) $path;
    }

    private function bookDirectory(string $path): string
    {
        return rtrim($this->libraryDirectory, '/\\') . '/' . $path;
    }

    /**
     * Nettoie un segment de chemin (dossier ou nom de fichier) : retire les caractères interdits
     * par les systèmes de fichiers, normalise les espaces, borne la longueur. Repli sur "Unknown".
     */
    private function sanitizeSegment(string $value): string
    {
        $value = preg_replace('/[\/\\\\:*?"<>|\x00-\x1f]/u', '', $value) ?? '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        $value = rtrim($value, ". \t"); // Windows n'aime pas les points/espaces en fin de segment.

        if (mb_strlen($value) > self::MAX_SEGMENT_LENGTH) {
            $value = rtrim(mb_substr($value, 0, self::MAX_SEGMENT_LENGTH), ". \t");
        }

        return $value === '' ? 'Unknown' : $value;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Impossible de créer le répertoire : {$directory}");
        }
    }

    /** Convertit une image quelconque en cover.jpg via GD (garantit un JPEG lisible par CoverService). */
    private function writeCover(string $bookDir, string $imageData): bool
    {
        $image = @imagecreatefromstring($imageData);
        if ($image === false) {
            return false;
        }

        $ok = imagejpeg($image, $bookDir . '/cover.jpg', 85);
        imagedestroy($image);

        return $ok;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $directory . '/' . $entry;
            is_dir($full) ? $this->removeDirectory($full) : @unlink($full);
        }

        @rmdir($directory);
    }
}
