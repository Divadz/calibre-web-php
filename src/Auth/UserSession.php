<?php

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;

final class UserSession
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly string $sessionKey,
        public readonly string $randomHash,
        public readonly ?string $ipFingerprint,
        public readonly DateTimeImmutable $expiresAt,
    ) {
    }

    public function isExpired(): bool
    {
        return $this->expiresAt < new DateTimeImmutable();
    }

    public function matchesValidator(string $validator): bool
    {
        return hash_equals($this->randomHash, hash('sha256', $validator));
    }
}
