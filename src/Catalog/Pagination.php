<?php

declare(strict_types=1);

namespace App\Catalog;

final class Pagination
{
    public readonly int $page;

    public readonly int $totalPages;

    public function __construct(
        int $page,
        public readonly int $perPage,
        public readonly int $totalItems,
    ) {
        $this->totalPages = max(1, (int) ceil($totalItems / $perPage));
        $this->page = max(1, min($page, $this->totalPages));
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->totalPages;
    }

    public function previousPage(): int
    {
        return max(1, $this->page - 1);
    }

    public function nextPage(): int
    {
        return min($this->totalPages, $this->page + 1);
    }
}
