<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\Role;
use App\Auth\RoleSet;
use App\Auth\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    private function makeUser(array $allowedTags = [], array $deniedTags = [], ?RoleSet $roles = null): User
    {
        return new User(
            id: 1,
            username: 'famille',
            email: null,
            passwordHash: 'irrelevant',
            roles: $roles ?? RoleSet::fromRoles(Role::Download),
            allowedTags: $allowedTags,
            deniedTags: $deniedTags,
            locale: 'fr',
        );
    }

    #[Test]
    public function hasRoleAndIsAdminReflectTheRoleSet(): void
    {
        $admin = $this->makeUser(roles: RoleSet::fromRoles(Role::Admin));
        $downloader = $this->makeUser(roles: RoleSet::fromRoles(Role::Download));

        self::assertTrue($admin->isAdmin());
        self::assertTrue($admin->hasRole(Role::Admin));
        self::assertFalse($downloader->isAdmin());
        self::assertTrue($downloader->hasRole(Role::Download));
    }

    #[Test]
    public function withoutAnyTagRestrictionEveryTagIsVisible(): void
    {
        $user = $this->makeUser();

        self::assertTrue($user->canSeeTag('Jeunesse'));
        self::assertTrue($user->canSeeTag('Adulte'));
    }

    #[Test]
    public function aDeniedTagIsNeverVisibleEvenIfAlsoAllowed(): void
    {
        $user = $this->makeUser(allowedTags: ['Adulte'], deniedTags: ['Adulte']);

        self::assertFalse($user->canSeeTag('Adulte'));
    }

    #[Test]
    public function withAnAllowlistOnlyListedTagsAreVisible(): void
    {
        $user = $this->makeUser(allowedTags: ['Jeunesse', 'BD']);

        self::assertTrue($user->canSeeTag('Jeunesse'));
        self::assertTrue($user->canSeeTag('BD'));
        self::assertFalse($user->canSeeTag('Adulte'));
    }

    #[Test]
    public function aDenylistBlocksASpecificTagButAllowsOthers(): void
    {
        $user = $this->makeUser(deniedTags: ['Adulte']);

        self::assertFalse($user->canSeeTag('Adulte'));
        self::assertTrue($user->canSeeTag('Jeunesse'));
    }
}
