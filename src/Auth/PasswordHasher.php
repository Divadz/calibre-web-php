<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Cahier des charges §5.2 : password_hash()/password_verify() (Argon2id) en remplacement de
 * werkzeug.security. Pas de migration de hash existant nécessaire (§9.3 — aucune base à migrer).
 */
final class PasswordHasher
{
    public function hash(string $plainPassword): string
    {
        return password_hash($plainPassword, PASSWORD_ARGON2ID);
    }

    public function verify(string $plainPassword, string $hash): bool
    {
        return password_verify($plainPassword, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID);
    }
}
