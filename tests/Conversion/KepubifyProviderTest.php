<?php

declare(strict_types=1);

namespace App\Tests\Conversion;

use App\Conversion\ConversionException;
use App\Conversion\KepubifyProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * La conversion kepubify réelle dépend du binaire Go (absent en CI/local) et a été prouvée en prod ;
 * on teste ici la sélection de conversion et les gardes d'entrée, pas l'exécution du binaire.
 */
final class KepubifyProviderTest extends TestCase
{
    #[Test]
    public function supportsOnlyEpubToKepub(): void
    {
        $provider = new KepubifyProvider('/nonexistent/kepubify', sys_get_temp_dir());

        self::assertTrue($provider->supports('EPUB', 'KEPUB'));
        self::assertFalse($provider->supports('EPUB', 'AZW3'));
        self::assertFalse($provider->supports('PDF', 'KEPUB'));
    }

    #[Test]
    public function convertRejectsUnsupportedConversion(): void
    {
        $provider = new KepubifyProvider('/nonexistent/kepubify', sys_get_temp_dir());

        $this->expectException(ConversionException::class);
        $provider->convert('/tmp/whatever.epub', 'EPUB', 'AZW3');
    }

    #[Test]
    public function convertThrowsWhenBinaryMissing(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'ep');
        $provider = new KepubifyProvider('/nonexistent/kepubify', sys_get_temp_dir());

        try {
            $this->expectException(ConversionException::class);
            $this->expectExceptionMessageMatches('/kepubify introuvable/');
            $provider->convert($source, 'EPUB', 'KEPUB');
        } finally {
            @unlink($source);
        }
    }
}
