<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\SuggestionRepository;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SuggestionRepositoryTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE series (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE publishers (id INTEGER PRIMARY KEY, name TEXT)');
        $this->pdo->exec('CREATE TABLE languages (id INTEGER PRIMARY KEY, lang_code TEXT)');
        foreach (['Eiichiro Oda', 'Naoki Urasawa', 'Osamu Tezuka', 'Kentarō Miura'] as $n) {
            $this->pdo->prepare('INSERT INTO authors (name) VALUES (?)')->execute([$n]);
        }
        foreach (['Aventure', 'Action', 'Comédie', 'Drame'] as $t) {
            $this->pdo->prepare('INSERT INTO tags (name) VALUES (?)')->execute([$t]);
        }
    }

    #[Test]
    public function suggestsMatchingValuesBySubstring(): void
    {
        $repo = new SuggestionRepository($this->pdo);

        self::assertSame(['Eiichiro Oda'], $repo->suggest('authors', 'oda'));
        self::assertContains('Naoki Urasawa', $repo->suggest('authors', 'a'));
    }

    #[Test]
    public function ordersPrefixMatchesFirst(): void
    {
        $this->pdo->prepare('INSERT INTO authors (name) VALUES (?)')->execute(['Ada Lovelace']);
        $repo = new SuggestionRepository($this->pdo);

        // « Ada… » (préfixe) doit passer devant « …a… » (Eiichiro Oda / Naoki Urasawa / Kentarō Miura).
        $results = $repo->suggest('authors', 'a', 10);
        self::assertSame('Ada Lovelace', $results[0]);
    }

    #[Test]
    public function respectsTheLimit(): void
    {
        $repo = new SuggestionRepository($this->pdo);

        self::assertCount(2, $repo->suggest('tags', 'e', 2));
    }

    #[Test]
    public function returnsEmptyForUnknownFieldOrBlankQuery(): void
    {
        $repo = new SuggestionRepository($this->pdo);

        self::assertSame([], $repo->suggest('books', 'x'));       // champ hors liste blanche
        self::assertSame([], $repo->suggest('authors', '   '));   // requête vide
    }

    #[Test]
    public function treatsLikeMetacharactersLiterally(): void
    {
        $this->pdo->prepare('INSERT INTO tags (name) VALUES (?)')->execute(['100%']);
        $repo = new SuggestionRepository($this->pdo);

        // « % » doit être cherché littéralement, pas comme joker (sinon tout remonterait).
        self::assertSame(['100%'], $repo->suggest('tags', '%'));
    }

    #[Test]
    public function suggestsLanguageCodes(): void
    {
        foreach (['fra', 'eng', 'jpn'] as $code) {
            $this->pdo->prepare('INSERT INTO languages (lang_code) VALUES (?)')->execute([$code]);
        }
        $repo = new SuggestionRepository($this->pdo);

        self::assertSame(['fra'], $repo->suggest('languages', 'fr'));
    }

    #[Test]
    public function existingTagsReturnsCalibreSpellingAndIgnoresUnknownOnes(): void
    {
        $this->pdo->prepare('INSERT INTO tags (name) VALUES (?)')->execute(['Épouvante']);
        $repo = new SuggestionRepository($this->pdo);

        self::assertSame(
            ['action' => 'Action', 'épouvante' => 'Épouvante'],
            $repo->existingTags(['action', 'ÉPOUVANTE', 'Inconnu']),
        );
        self::assertSame([], $repo->existingTags([]));
    }
}
