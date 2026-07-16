<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\FileResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FileResponseTest extends TestCase
{
    #[Test]
    public function noRangeHeaderReturnsNull(): void
    {
        self::assertNull(FileResponse::parseRange(null, 1000));
    }

    #[Test]
    public function aStartOnlyRangeGoesToTheEndOfTheFile(): void
    {
        self::assertSame([500, 999], FileResponse::parseRange('bytes=500-', 1000));
    }

    #[Test]
    public function aStartAndEndRangeIsReturnedAsIs(): void
    {
        self::assertSame([0, 99], FileResponse::parseRange('bytes=0-99', 1000));
    }

    #[Test]
    public function aSuffixRangeReturnsTheLastNBytes(): void
    {
        self::assertSame([900, 999], FileResponse::parseRange('bytes=-100', 1000));
    }

    #[Test]
    public function anEndBeyondTheFileSizeIsClampedToTheLastByte(): void
    {
        self::assertSame([0, 999], FileResponse::parseRange('bytes=0-99999', 1000));
    }

    #[Test]
    public function aMalformedHeaderReturnsNull(): void
    {
        self::assertNull(FileResponse::parseRange('not-a-range', 1000));
        self::assertNull(FileResponse::parseRange('bytes=-', 1000));
    }

    #[Test]
    public function aStartAtOrPastTheFileSizeReturnsNull(): void
    {
        self::assertNull(FileResponse::parseRange('bytes=1000-', 1000));
    }

    #[Test]
    public function aStartAfterTheEndReturnsNull(): void
    {
        self::assertNull(FileResponse::parseRange('bytes=500-100', 1000));
    }

    #[Test]
    public function contentDispositionUsesAttachmentByDefaultWithBothFilenameForms(): void
    {
        $header = FileResponse::contentDispositionHeader('Étrange Roman.epub', true);

        self::assertStringStartsWith('attachment; filename="', $header);
        self::assertStringContainsString("filename*=UTF-8''", $header);
        self::assertStringContainsString(rawurlencode('Étrange Roman.epub'), $header);
    }

    #[Test]
    public function contentDispositionUsesInlineWhenNotForcingDownload(): void
    {
        self::assertStringStartsWith('inline; filename="', FileResponse::contentDispositionHeader('cover.jpg', false));
    }

    #[Test]
    public function contentDispositionAsciiFallbackReplacesNonAsciiCharacters(): void
    {
        $header = FileResponse::contentDispositionHeader('Étrange.epub', true);

        self::assertStringContainsString('filename="_trange.epub"', $header);
    }
}
