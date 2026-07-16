<?php

declare(strict_types=1);

namespace App\Admin;

/** Occupation disque du compte (espace), extraite de la sortie de la commande `quota`. */
final class QuotaUsage
{
    public function __construct(
        public readonly int $usedBytes,
        public readonly int $limitBytes,
        public readonly bool $overLimit,
    ) {
    }

    public function percent(): float
    {
        if ($this->limitBytes <= 0) {
            return 0.0;
        }

        return min(100.0, round($this->usedBytes / $this->limitBytes * 100, 1));
    }

    public function freeBytes(): int
    {
        return max(0, $this->limitBytes - $this->usedBytes);
    }
}
