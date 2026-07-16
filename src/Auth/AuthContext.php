<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\HttpException;

/** Utilisateur courant de la requête (ou anonyme) + vérifications de rôle pour les contrôleurs. */
final class AuthContext
{
    public function __construct(
        private readonly ?User $user,
        private readonly ?string $sessionKey = null,
    ) {
    }

    public static function anonymous(): self
    {
        return new self(null);
    }

    public function user(): ?User
    {
        return $this->user;
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    public function sessionKey(): ?string
    {
        return $this->sessionKey;
    }

    public function requireLogin(): User
    {
        if ($this->user === null) {
            throw HttpException::unauthorized('Connexion requise.');
        }

        return $this->user;
    }

    public function requireRole(Role $role): User
    {
        $user = $this->requireLogin();

        if (!$user->hasRole($role)) {
            throw HttpException::forbidden("Rôle requis : {$role->label()}.");
        }

        return $user;
    }
}
