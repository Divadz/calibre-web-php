<?php

declare(strict_types=1);

namespace App\Catalog;

final class Identifier
{
    public function __construct(
        public readonly string $type,
        public readonly string $value,
    ) {
    }
}
