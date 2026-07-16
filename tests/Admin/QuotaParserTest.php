<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Admin\QuotaParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QuotaParserTest extends TestCase
{
    #[Test]
    public function parsesRealQuotaOutput(): void
    {
        $output = <<<TXT
        Disk quotas for user u40442750 (uid 3498952):
             Filesystem   space   quota   limit   grace   files   quota   limit   grace
        /dev/mars/infong283
                          97597M   108G    108G           35855    263k    263k
        TXT;

        $usage = QuotaParser::parse($output);

        self::assertNotNull($usage);
        self::assertSame(97597 * 1024 ** 2, $usage->usedBytes);
        self::assertSame(108 * 1024 ** 3, $usage->limitBytes);
        self::assertFalse($usage->overLimit);
        self::assertGreaterThan(85.0, $usage->percent());
        self::assertLessThan(90.0, $usage->percent());
    }

    #[Test]
    public function detectsOverLimitAsterisk(): void
    {
        $output = "/dev/mars/infong283\n   108G*   108G   108G   35855   263k   263k";

        $usage = QuotaParser::parse($output);

        self::assertNotNull($usage);
        self::assertTrue($usage->overLimit);
        self::assertSame(0, $usage->freeBytes());
        self::assertSame(100.0, $usage->percent());
    }

    #[Test]
    public function returnsNullWhenNoNumbers(): void
    {
        self::assertNull(QuotaParser::parse('quota: command not found'));
        self::assertNull(QuotaParser::parse(''));
    }
}
