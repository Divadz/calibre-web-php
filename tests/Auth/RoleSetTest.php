<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\Role;
use App\Auth\RoleSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RoleSetTest extends TestCase
{
    #[Test]
    public function noneHasNoRoles(): void
    {
        $roles = RoleSet::none();

        self::assertFalse($roles->has(Role::Admin));
        self::assertSame(0, $roles->toInt());
    }

    #[Test]
    public function fromRolesCombinesMultipleFlags(): void
    {
        $roles = RoleSet::fromRoles(Role::Download, Role::Viewer);

        self::assertTrue($roles->has(Role::Download));
        self::assertTrue($roles->has(Role::Viewer));
        self::assertFalse($roles->has(Role::Admin));
        self::assertFalse($roles->has(Role::Upload));
    }

    #[Test]
    public function fromIntRoundTripsWithToInt(): void
    {
        $original = RoleSet::fromRoles(Role::Admin, Role::Download, Role::Upload);

        $roundTripped = RoleSet::fromInt($original->toInt());

        self::assertSame($original->toInt(), $roundTripped->toInt());
        self::assertTrue($roundTripped->has(Role::Admin));
    }

    #[Test]
    public function withAddsARoleImmutably(): void
    {
        $before = RoleSet::none();
        $after = $before->with(Role::Download);

        self::assertFalse($before->has(Role::Download));
        self::assertTrue($after->has(Role::Download));
    }

    #[Test]
    public function withoutRemovesARoleImmutably(): void
    {
        $before = RoleSet::fromRoles(Role::Admin, Role::Download);
        $after = $before->without(Role::Download);

        self::assertTrue($before->has(Role::Download));
        self::assertFalse($after->has(Role::Download));
        self::assertTrue($after->has(Role::Admin));
    }

    #[Test]
    public function toArrayListsOnlyPresentRoles(): void
    {
        $roles = RoleSet::fromRoles(Role::Download, Role::Upload);

        self::assertEqualsCanonicalizing([Role::Download, Role::Upload], $roles->toArray());
    }
}
