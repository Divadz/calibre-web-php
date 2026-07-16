<?php

declare(strict_types=1);

namespace App\Tests\Support;

use DateTimeImmutable;
use PDO;

/**
 * Réplique le schéma réel de metadata.db (Calibre, extrait de library/metadata.db le
 * 2026-07-16) pour les tests — ce schéma n'est pas le nôtre à migrer, juste à lire/écrire.
 */
final class InMemoryCalibreDatabase
{
    public static function empty(): PDO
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

        return $pdo;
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
