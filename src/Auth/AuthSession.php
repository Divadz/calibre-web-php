<?php

declare(strict_types=1);

namespace App\Auth;

/** Résultat d'un login réussi : à transmettre au client (session PHP + cookie remember-me). */
final class AuthSession
{
    public function __construct(
        public readonly User $user,
        public readonly string $sessionKey,
        public readonly string $validator,
    ) {
    }
}
