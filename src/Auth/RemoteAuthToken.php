<?php

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;

final class RemoteAuthToken
{
    public function __construct(
        public readonly int $id,
        public readonly string $token,
        public readonly ?int $userId,
        public readonly bool $verified,
        public readonly DateTimeImmutable $expiresAt,
    ) {
    }

    public function isExpired(): bool
    {
        return $this->expiresAt < new DateTimeImmutable();
    }
}
