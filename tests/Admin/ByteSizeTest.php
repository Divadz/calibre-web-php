<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Admin\ByteSize;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ByteSizeTest extends TestCase
{
    #[Test]
    public function formatsBytesWithAdaptiveUnits(): void
    {
        self::assertSame('0 o', ByteSize::humanize(0));
        self::assertSame('512 o', ByteSize::humanize(512));
        self::assertSame('1,0 Ko', ByteSize::humanize(1024));
        self::assertSame('1,5 Ko', ByteSize::humanize(1536));
        self::assertSame('1,0 Mo', ByteSize::humanize(1024 ** 2));
        self::assertSame('1,0 Go', ByteSize::humanize(1024 ** 3));
    }

    #[Test]
    public function dropsDecimalsForLargeMantissa(): void
    {
        // 500 Mo → pas de décimale (mantisse ≥ 100).
        self::assertSame('500 Mo', ByteSize::humanize(500 * 1024 ** 2));
    }

    #[Test]
    public function clampsNegativeToZero(): void
    {
        self::assertSame('0 o', ByteSize::humanize(-42));
    }
}
