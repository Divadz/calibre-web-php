<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\Pagination;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PaginationTest extends TestCase
{
    #[Test]
    public function itComputesTotalPagesAndOffset(): void
    {
        $pagination = new Pagination(page: 2, perPage: 10, totalItems: 25);

        self::assertSame(3, $pagination->totalPages);
        self::assertSame(10, $pagination->offset());
        self::assertTrue($pagination->hasPrevious());
        self::assertTrue($pagination->hasNext());
        self::assertSame(1, $pagination->previousPage());
        self::assertSame(3, $pagination->nextPage());
    }

    #[Test]
    public function itClampsAPageRequestedBeyondTheLastPage(): void
    {
        $pagination = new Pagination(page: 99, perPage: 10, totalItems: 25);

        self::assertSame(3, $pagination->page);
        self::assertFalse($pagination->hasNext());
    }

    #[Test]
    public function itClampsAPageBelowOne(): void
    {
        $pagination = new Pagination(page: 0, perPage: 10, totalItems: 25);

        self::assertSame(1, $pagination->page);
        self::assertFalse($pagination->hasPrevious());
    }

    #[Test]
    public function withNoItemsThereIsStillExactlyOnePage(): void
    {
        $pagination = new Pagination(page: 1, perPage: 10, totalItems: 0);

        self::assertSame(1, $pagination->totalPages);
        self::assertSame(1, $pagination->page);
        self::assertSame(0, $pagination->offset());
    }
}
