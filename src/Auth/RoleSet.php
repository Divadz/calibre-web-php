<?php

declare(strict_types=1);

namespace App\Auth;

final class RoleSet
{
    private function __construct(
        private readonly int $mask,
    ) {
    }

    public static function fromInt(int $mask): self
    {
        return new self($mask);
    }

    public static function fromRoles(Role ...$roles): self
    {
        $mask = 0;
        foreach ($roles as $role) {
            $mask |= $role->value;
        }

        return new self($mask);
    }

    public static function none(): self
    {
        return new self(0);
    }

    public function has(Role $role): bool
    {
        return ($this->mask & $role->value) === $role->value;
    }

    public function with(Role $role): self
    {
        return new self($this->mask | $role->value);
    }

    public function without(Role $role): self
    {
        return new self($this->mask & ~$role->value);
    }

    /** @return list<Role> */
    public function toArray(): array
    {
        return array_values(array_filter(
            Role::cases(),
            fn (Role $role): bool => $this->has($role),
        ));
    }

    public function toInt(): int
    {
        return $this->mask;
    }
}
