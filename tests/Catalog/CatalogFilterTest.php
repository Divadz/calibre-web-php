<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Auth\RoleSet;
use App\Auth\User;
use App\Catalog\CatalogFilter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CatalogFilterTest extends TestCase
{
    private function user(array $allowedTags = [], array $deniedTags = []): User
    {
        return new User(1, 'u', null, 'hash', RoleSet::none(), $allowedTags, $deniedTags, 'fr');
    }

    #[Test]
    public function noneProducesAnAlwaysTrueFragmentWithNoParams(): void
    {
        $fragment = CatalogFilter::none()->sqlFragment();

        self::assertSame('1=1', $fragment['sql']);
        self::assertSame([], $fragment['params']);
    }

    #[Test]
    public function forUserWithNullUserBehavesLikeNone(): void
    {
        $fragment = CatalogFilter::forUser(null)->sqlFragment();

        self::assertSame('1=1', $fragment['sql']);
    }

    #[Test]
    public function allowedTagsProduceAnExistsClauseWithTheTagNamesAsParams(): void
    {
        $fragment = CatalogFilter::forUser($this->user(allowedTags: ['Jeunesse', 'BD']))->sqlFragment();

        self::assertStringContainsString('EXISTS', $fragment['sql']);
        self::assertStringNotContainsString('NOT EXISTS', $fragment['sql']);
        self::assertSame(['Jeunesse', 'BD'], $fragment['params']);
    }

    #[Test]
    public function deniedTagsProduceANotExistsClause(): void
    {
        $fragment = CatalogFilter::forUser($this->user(deniedTags: ['Adulte']))->sqlFragment();

        self::assertStringContainsString('NOT EXISTS', $fragment['sql']);
        self::assertSame(['Adulte'], $fragment['params']);
    }

    #[Test]
    public function bothListsCombineWithAnd(): void
    {
        $fragment = CatalogFilter::forUser($this->user(allowedTags: ['Jeunesse'], deniedTags: ['Adulte']))->sqlFragment();

        self::assertStringContainsString('EXISTS', $fragment['sql']);
        self::assertStringContainsString('NOT EXISTS', $fragment['sql']);
        self::assertStringContainsString(' AND ', $fragment['sql']);
        self::assertSame(['Jeunesse', 'Adulte'], $fragment['params']);
    }
}
