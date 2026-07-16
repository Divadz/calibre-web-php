<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\MimeTypes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MimeTypesTest extends TestCase
{
    #[Test]
    public function itResolvesKnownFormatsCaseInsensitively(): void
    {
        self::assertSame('application/epub+zip', MimeTypes::forExtension('EPUB'));
        self::assertSame('application/epub+zip', MimeTypes::forExtension('epub'));
        self::assertSame('application/pdf', MimeTypes::forExtension('pdf'));
    }

    #[Test]
    public function itFallsBackToOctetStreamForUnknownFormats(): void
    {
        self::assertSame('application/octet-stream', MimeTypes::forExtension('WEIRD'));
    }
}
