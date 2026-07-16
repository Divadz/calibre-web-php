<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Database\CalibreFunctions;
use DateTimeImmutable;
use PDO;

/**
 * Réplique le schéma réel de metadata.db (Calibre, extrait de library/metadata.db le
 * 2026-07-16) pour les tests — ce schéma n'est pas le nôtre à migrer, juste à lire/écrire.
 */
final class InMemoryCalibreDatabase
{
    /**
     * @param bool $withTriggers Ajoute les triggers d'écriture réels de Calibre
     *   (title_sort/uuid4, contraintes FK, cascade de suppression) + enregistre les fonctions
     *   SQLite custom. Réservé aux tests du chemin d'écriture (CalibreWriter) pour une fidélité
     *   maximale ; laissé à false par défaut afin de ne pas modifier les tests de lecture existants.
     */
    public static function empty(bool $withTriggers = false, bool $withCustomColumns = false): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $pdo->exec(<<<'SQL'
            CREATE TABLE books (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL DEFAULT 'Unknown' COLLATE NOCASE,
                sort TEXT COLLATE NOCASE,
                timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                pubdate TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                series_index REAL NOT NULL DEFAULT 1.0,
                author_sort TEXT COLLATE NOCASE,
                isbn TEXT DEFAULT "" COLLATE NOCASE,
                path TEXT NOT NULL DEFAULT "",
                uuid TEXT,
                has_cover BOOL DEFAULT 0,
                last_modified TIMESTAMP NOT NULL DEFAULT "2000-01-01 00:00:00+00:00"
            );
            CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE, sort TEXT COLLATE NOCASE, link TEXT NOT NULL DEFAULT "", UNIQUE(name));
            CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE, UNIQUE(name));
            CREATE TABLE series (id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE, sort TEXT COLLATE NOCASE, UNIQUE(name));
            CREATE TABLE publishers (id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE, sort TEXT COLLATE NOCASE, UNIQUE(name));
            CREATE TABLE ratings (id INTEGER PRIMARY KEY, rating INTEGER CHECK(rating > -1 AND rating < 11), UNIQUE(rating));
            CREATE TABLE languages (id INTEGER PRIMARY KEY, lang_code TEXT NOT NULL COLLATE NOCASE, UNIQUE(lang_code));
            CREATE TABLE identifiers (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, type TEXT NOT NULL DEFAULT "isbn" COLLATE NOCASE, val TEXT NOT NULL COLLATE NOCASE, UNIQUE(book, type));
            CREATE TABLE comments (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, text TEXT NOT NULL COLLATE NOCASE, UNIQUE(book));
            CREATE TABLE data (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, format TEXT NOT NULL COLLATE NOCASE, uncompressed_size INTEGER NOT NULL, name TEXT NOT NULL, UNIQUE(book, format));
            CREATE TABLE books_authors_link (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, author INTEGER NOT NULL, UNIQUE(book, author));
            CREATE TABLE books_languages_link (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, lang_code INTEGER NOT NULL, item_order INTEGER NOT NULL DEFAULT 0, UNIQUE(book, lang_code));
            CREATE TABLE books_publishers_link (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, publisher INTEGER NOT NULL, UNIQUE(book));
            CREATE TABLE books_ratings_link (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, rating INTEGER NOT NULL, UNIQUE(book, rating));
            CREATE TABLE books_series_link (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, series INTEGER NOT NULL, UNIQUE(book));
            CREATE TABLE books_tags_link (id INTEGER PRIMARY KEY, book INTEGER NOT NULL, tag INTEGER NOT NULL, UNIQUE(book, tag));
            SQL);

        if ($withTriggers) {
            self::installWriteTriggers($pdo);
        }

        if ($withCustomColumns) {
            self::installShelfCustomColumn($pdo);
        }

        return $pdo;
    }

    /**
     * Reproduit la colonne perso normalisée multi-valeurs « étagère » (id 5) de la vraie
     * bibliothèque (extrait le 2026-07-17) : table de valeurs, table de liaison et triggers fkc
     * (ordre d'insertion valeur→lien, cascade de suppression). Sert aux tests des colonnes perso.
     */
    private static function installShelfCustomColumn(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE custom_columns (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                label TEXT NOT NULL,
                name TEXT NOT NULL,
                datatype TEXT NOT NULL,
                mark_for_delete BOOL DEFAULT 0 NOT NULL,
                editable BOOL DEFAULT 1 NOT NULL,
                display TEXT DEFAULT "{}" NOT NULL,
                is_multiple BOOL DEFAULT 0 NOT NULL,
                normalized BOOL NOT NULL,
                UNIQUE(label)
            );
            INSERT INTO custom_columns (id, label, name, datatype, is_multiple, normalized)
            VALUES (5, 'shelf', 'Etagère', 'text', 1, 1);
            CREATE TABLE custom_column_5(
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                value TEXT NOT NULL COLLATE NOCASE,
                link TEXT NOT NULL DEFAULT '',
                UNIQUE(value)
            );
            CREATE TABLE books_custom_column_5_link(
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                book INTEGER NOT NULL,
                value INTEGER NOT NULL,
                UNIQUE(book, value)
            );
            CREATE TRIGGER fkc_insert_books_custom_column_5_link
                BEFORE INSERT ON books_custom_column_5_link
                BEGIN
                    SELECT CASE
                        WHEN (SELECT id FROM books WHERE id=NEW.book) IS NULL
                        THEN RAISE(ABORT, 'Foreign key violation: book not in books')
                        WHEN (SELECT id FROM custom_column_5 WHERE id=NEW.value) IS NULL
                        THEN RAISE(ABORT, 'Foreign key violation: value not in custom_column_5')
                    END;
                END;
            CREATE TRIGGER fkc_delete_books_custom_column_5_link
                AFTER DELETE ON custom_column_5
                BEGIN
                    DELETE FROM books_custom_column_5_link WHERE value=OLD.id;
                END;
            SQL);
    }

    /**
     * Ajoute des étagères (colonne perso 5) à un livre existant, en créant les valeurs au besoin.
     * Suppose que la colonne perso a été installée (withCustomColumns=true).
     *
     * @param list<string> $shelves
     */
    public static function setShelves(PDO $pdo, int $bookId, array $shelves): void
    {
        foreach ($shelves as $shelf) {
            $select = $pdo->prepare('SELECT id FROM custom_column_5 WHERE value = ?');
            $select->execute([$shelf]);
            $valueId = $select->fetchColumn();
            if ($valueId === false) {
                $pdo->prepare('INSERT INTO custom_column_5 (value) VALUES (?)')->execute([$shelf]);
                $valueId = (int) $pdo->lastInsertId();
            }
            $pdo->prepare('INSERT OR IGNORE INTO books_custom_column_5_link (book, value) VALUES (?, ?)')
                ->execute([$bookId, (int) $valueId]);
        }
    }

    /**
     * Sous-ensemble des triggers réels de metadata.db pertinents pour le chemin d'écriture
     * (extraits le 2026-07-16), + enregistrement des fonctions custom title_sort/uuid4.
     */
    private static function installWriteTriggers(PDO $pdo): void
    {
        $pdo->sqliteCreateFunction('title_sort', CalibreFunctions::titleSort(...), 1);
        $pdo->sqliteCreateFunction('uuid4', CalibreFunctions::uuid4(...), 0);

        $pdo->exec(<<<'SQL'
            CREATE TRIGGER books_insert_trg AFTER INSERT ON books
            BEGIN
                UPDATE books SET sort=title_sort(NEW.title), uuid=uuid4() WHERE id=NEW.id;
            END;
            CREATE TRIGGER books_update_trg AFTER UPDATE ON books
            BEGIN
                UPDATE books SET sort=title_sort(NEW.title) WHERE id=NEW.id AND OLD.title <> NEW.title;
            END;
            CREATE TRIGGER series_insert_trg AFTER INSERT ON series
            BEGIN
                UPDATE series SET sort=title_sort(NEW.name) WHERE id=NEW.id;
            END;
            CREATE TRIGGER series_update_trg AFTER UPDATE ON series
            BEGIN
                UPDATE series SET sort=title_sort(NEW.name) WHERE id=NEW.id;
            END;
            CREATE TRIGGER books_delete_trg AFTER DELETE ON books
            BEGIN
                DELETE FROM books_authors_link WHERE book=OLD.id;
                DELETE FROM books_publishers_link WHERE book=OLD.id;
                DELETE FROM books_ratings_link WHERE book=OLD.id;
                DELETE FROM books_series_link WHERE book=OLD.id;
                DELETE FROM books_tags_link WHERE book=OLD.id;
                DELETE FROM books_languages_link WHERE book=OLD.id;
                DELETE FROM data WHERE book=OLD.id;
                DELETE FROM comments WHERE book=OLD.id;
                DELETE FROM identifiers WHERE book=OLD.id;
            END;
            CREATE TRIGGER fkc_delete_on_authors BEFORE DELETE ON authors
            BEGIN
                SELECT CASE WHEN (SELECT COUNT(id) FROM books_authors_link WHERE author=OLD.id) > 0
                    THEN RAISE(ABORT, 'Foreign key violation: authors is still referenced') END;
            END;
            CREATE TRIGGER fkc_delete_on_series BEFORE DELETE ON series
            BEGIN
                SELECT CASE WHEN (SELECT COUNT(id) FROM books_series_link WHERE series=OLD.id) > 0
                    THEN RAISE(ABORT, 'Foreign key violation: series is still referenced') END;
            END;
            CREATE TRIGGER fkc_delete_on_tags BEFORE DELETE ON tags
            BEGIN
                SELECT CASE WHEN (SELECT COUNT(id) FROM books_tags_link WHERE tag=OLD.id) > 0
                    THEN RAISE(ABORT, 'Foreign key violation: tags is still referenced') END;
            END;
            CREATE TRIGGER fkc_delete_on_publishers BEFORE DELETE ON publishers
            BEGIN
                SELECT CASE WHEN (SELECT COUNT(id) FROM books_publishers_link WHERE publisher=OLD.id) > 0
                    THEN RAISE(ABORT, 'Foreign key violation: publishers is still referenced') END;
            END;
            SQL);
    }

    /**
     * Insère un livre minimal et retourne son id. $extra permet de personnaliser
     * title/authors/tags/series/rating/formats/timestamp/comment pour un test donné.
     *
     * @param array{
     *     title?: string,
     *     authors?: list<string>,
     *     tags?: list<string>,
     *     series?: string,
     *     seriesIndex?: float,
     *     rating?: int,
     *     formats?: list<string>,
     *     timestamp?: string,
     *     comment?: string,
     *     hasCover?: bool,
     * } $extra
     */
    public static function insertBook(PDO $pdo, array $extra = []): int
    {
        $title = $extra['title'] ?? 'Sample Book';
        $timestamp = $extra['timestamp'] ?? (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $statement = $pdo->prepare(
            'INSERT INTO books (title, sort, timestamp, pubdate, path, uuid, has_cover, last_modified)
             VALUES (:title, :sort, :timestamp, :timestamp, :path, :uuid, :has_cover, :timestamp)',
        );
        $statement->execute([
            'title' => $title,
            'sort' => $title,
            'timestamp' => $timestamp,
            'path' => 'Author/' . $title,
            'uuid' => bin2hex(random_bytes(8)),
            'has_cover' => ($extra['hasCover'] ?? false) ? 1 : 0,
        ]);
        $bookId = (int) $pdo->lastInsertId();

        foreach ($extra['authors'] ?? ['Sample Author'] as $authorName) {
            $authorId = self::findOrCreate($pdo, 'authors', $authorName);
            $pdo->prepare('INSERT INTO books_authors_link (book, author) VALUES (?, ?)')->execute([$bookId, $authorId]);
        }

        foreach ($extra['tags'] ?? [] as $tagName) {
            $tagId = self::findOrCreate($pdo, 'tags', $tagName);
            $pdo->prepare('INSERT INTO books_tags_link (book, tag) VALUES (?, ?)')->execute([$bookId, $tagId]);
        }

        if (isset($extra['series'])) {
            $seriesId = self::findOrCreate($pdo, 'series', $extra['series']);
            $pdo->prepare('INSERT INTO books_series_link (book, series) VALUES (?, ?)')->execute([$bookId, $seriesId]);
            $pdo->prepare('UPDATE books SET series_index = ? WHERE id = ?')
                ->execute([$extra['seriesIndex'] ?? 1.0, $bookId]);
        }

        if (isset($extra['rating'])) {
            $ratingId = self::findOrCreateRating($pdo, $extra['rating']);
            $pdo->prepare('INSERT INTO books_ratings_link (book, rating) VALUES (?, ?)')->execute([$bookId, $ratingId]);
        }

        if (isset($extra['comment'])) {
            $pdo->prepare('INSERT INTO comments (book, text) VALUES (?, ?)')->execute([$bookId, $extra['comment']]);
        }

        foreach ($extra['formats'] ?? ['EPUB'] as $format) {
            $pdo->prepare('INSERT INTO data (book, format, uncompressed_size, name) VALUES (?, ?, ?, ?)')
                ->execute([$bookId, strtoupper($format), 123456, $title]);
        }

        return $bookId;
    }

    private static function findOrCreate(PDO $pdo, string $table, string $name): int
    {
        $select = $pdo->prepare("SELECT id FROM {$table} WHERE name = ?");
        $select->execute([$name]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        // "tags" n'a pas de colonne "sort", contrairement à "authors"/"series".
        $insert = $table === 'tags'
            ? $pdo->prepare('INSERT INTO tags (name) VALUES (?)')
            : $pdo->prepare("INSERT INTO {$table} (name, sort) VALUES (?, ?)");
        $insert->execute($table === 'tags' ? [$name] : [$name, $name]);

        return (int) $pdo->lastInsertId();
    }

    private static function findOrCreateRating(PDO $pdo, int $rating): int
    {
        $select = $pdo->prepare('SELECT id FROM ratings WHERE rating = ?');
        $select->execute([$rating]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $insert = $pdo->prepare('INSERT INTO ratings (rating) VALUES (?)');
        $insert->execute([$rating]);

        return (int) $pdo->lastInsertId();
    }
}
