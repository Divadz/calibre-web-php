<?php

declare(strict_types=1);

namespace App\Tests\I18n;

use App\I18n\LocaleResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LocaleResolverTest extends TestCase
{
    #[Test]
    public function returnsTheFirstSupportedCandidate(): void
    {
        self::assertSame('en', LocaleResolver::resolve(['en', 'fr']));
    }

    #[Test]
    public function skipsNullAndUnsupportedCandidatesByPriority(): void
    {
        // Choix explicite absent, préférence utilisateur inconnue (« de »), puis Accept-Language « en ».
        self::assertSame('en', LocaleResolver::resolve([null, 'de', 'en']));
    }

    #[Test]
    public function normalizesRegionalVariants(): void
    {
        self::assertSame('en', LocaleResolver::resolve(['en-US']));
    }

    #[Test]
    public function normalizesAcceptLanguageHeader(): void
    {
        self::assertSame('fr', LocaleResolver::resolve(['fr,en;q=0.8']));
    }

    #[Test]
    public function fallsBackToFrenchWhenNothingMatches(): void
    {
        self::assertSame('fr', LocaleResolver::resolve([null, '', 'de', 'es-ES']));
    }

    #[Test]
    public function fallsBackToFrenchOnAnEmptyCandidateList(): void
    {
        self::assertSame('fr', LocaleResolver::resolve([]));
    }
}
