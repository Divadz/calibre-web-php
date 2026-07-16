<?php

declare(strict_types=1);

namespace App\Tests\Conversion;

use App\Conversion\ConversionProviderRegistry;
use App\Tests\Support\FakeConversionProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConversionProviderRegistryTest extends TestCase
{
    #[Test]
    public function picksTheProviderThatSupportsTheConversion(): void
    {
        $kepubify = new FakeConversionProvider('kepubify', [['EPUB', 'KEPUB']]);
        $cloud = new FakeConversionProvider('cloudconvert', [['EPUB', 'AZW3']]);
        $registry = new ConversionProviderRegistry([$kepubify, $cloud]);

        self::assertSame($cloud, $registry->forConversion('EPUB', 'AZW3'));
        self::assertSame($kepubify, $registry->forConversion('EPUB', 'KEPUB'));
    }

    #[Test]
    public function honoursPreferredProviderName(): void
    {
        $a = new FakeConversionProvider('a', [['EPUB', 'AZW3']]);
        $b = new FakeConversionProvider('b', [['EPUB', 'AZW3']]);
        $registry = new ConversionProviderRegistry([$a, $b]);

        self::assertSame($b, $registry->forConversion('EPUB', 'AZW3', 'b'));
    }

    #[Test]
    public function fallsBackToAnyCapableProviderWhenPreferredCannotHandleIt(): void
    {
        $kepubify = new FakeConversionProvider('kepubify', [['EPUB', 'KEPUB']]);
        $cloud = new FakeConversionProvider('cloudconvert', [['EPUB', 'AZW3']]);
        $registry = new ConversionProviderRegistry([$kepubify, $cloud]);

        // Le moteur préféré ne gère pas AZW3 → on retombe sur un moteur capable.
        self::assertSame($cloud, $registry->forConversion('EPUB', 'AZW3', 'kepubify'));
    }

    #[Test]
    public function returnsNullWhenNothingSupportsTheConversion(): void
    {
        $registry = new ConversionProviderRegistry([new FakeConversionProvider('kepubify', [['EPUB', 'KEPUB']])]);

        self::assertNull($registry->forConversion('PDF', 'AZW3'));
    }
}
