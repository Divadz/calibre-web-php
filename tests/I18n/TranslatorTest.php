<?php

declare(strict_types=1);

namespace App\Tests\I18n;

use App\I18n\Translator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslatorTest extends TestCase
{
    #[Test]
    public function returnsTheTranslationWhenPresent(): void
    {
        $t = new Translator('en', ['Bibliothèque' => 'Library']);

        self::assertSame('Library', $t->translate('Bibliothèque'));
    }

    #[Test]
    public function fallsBackToTheFrenchSourceKeyWhenMissing(): void
    {
        $t = new Translator('en', []);

        self::assertSame('Recherche', $t->translate('Recherche'));
    }

    #[Test]
    public function substitutesNamedParameters(): void
    {
        $t = new Translator('en', ['Page %page% / %total%' => 'Page %page% of %total%']);

        self::assertSame('Page 2 of 5', $t->translate('Page %page% / %total%', ['page' => 2, 'total' => 5]));
    }

    #[Test]
    public function substitutesParametersEvenOnFallback(): void
    {
        $t = new Translator('fr', []);

        self::assertSame('Télécharger EPUB', $t->translate('Télécharger %format%', ['format' => 'EPUB']));
    }
}
