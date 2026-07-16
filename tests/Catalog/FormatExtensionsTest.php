<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\FormatExtensions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FormatExtensionsTest extends TestCase
{
    #[Test]
    public function standardFormatsUseLowercaseExtension(): void
    {
        self::assertSame('.epub', FormatExtensions::forFormat('EPUB'));
        self::assertSame('.azw3', FormatExtensions::forFormat('AZW3'));
        self::assertSame('.pdf', FormatExtensions::forFormat('pdf'));
    }

    #[Test]
    public function kepubUsesDoubleExtensionRecognisedByKobo(): void
    {
        self::assertSame('.kepub.epub', FormatExtensions::forFormat('KEPUB'));
        self::assertSame('.kepub.epub', FormatExtensions::forFormat('kepub'));
    }
}
