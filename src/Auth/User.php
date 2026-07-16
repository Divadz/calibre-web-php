<?php

declare(strict_types=1);

namespace App\Auth;

final class User
{
    /**
     * @param list<string> $allowedTags
     * @param list<string> $deniedTags
     */
    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly ?string $email,
        public readonly string $passwordHash,
        public readonly RoleSet $roles,
        public readonly array $allowedTags,
        public readonly array $deniedTags,
        public readonly string $locale,
        public readonly ?string $kindleEmail = null,
        public readonly ?string $koboSyncToken = null,
    ) {
    }

    public function hasRole(Role $role): bool
    {
        return $this->roles->has($role);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::Admin);
    }

    /** Un tag est visible s'il n'est pas explicitement interdit, et — si une liste blanche existe — s'il y figure. */
    public function canSeeTag(string $tag): bool
    {
        if (in_array($tag, $this->deniedTags, true)) {
            return false;
        }

        if ($this->allowedTags === []) {
            return true;
        }

        return in_array($tag, $this->allowedTags, true);
    }
}
