<?php

declare(strict_types=1);

namespace App\Catalog;

final class Author
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?string $sort,
    ) {
    }
}
