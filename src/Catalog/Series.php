<?php

declare(strict_types=1);

namespace App\Catalog;

final class Series
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
    ) {
    }
}
