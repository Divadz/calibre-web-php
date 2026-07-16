<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\Role;
use App\Auth\RoleSet;
use App\Auth\UserRepository;
use App\Tests\Support\InMemoryDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UserRepositoryTest extends TestCase
{
    private UserRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new UserRepository(InMemoryDatabase::migrated());
    }

    #[Test]
    public function itCreatesAndRetrievesAUserByUsername(): void
    {
        $created = $this->repository->create(
            'famille',
            'famille@example.test',
            'hash',
            RoleSet::fromRoles(Role::Download),
            ['Jeunesse'],
            ['Adulte'],
            'fr',
        );

        $found = $this->repository->findByUsername('famille');

        self::assertNotNull($found);
        self::assertSame($created->id, $found->id);
        self::assertSame('famille@example.test', $found->email);
        self::assertTrue($found->hasRole(Role::Download));
        self::assertSame(['Jeunesse'], $found->allowedTags);
        self::assertSame(['Adulte'], $found->deniedTags);
    }

    #[Test]
    public function findByUsernameReturnsNullWhenNotFound(): void
    {
        self::assertNull($this->repository->findByUsername('does-not-exist'));
    }

    #[Test]
    public function usernameExistsReflectsPresence(): void
    {
        $this->repository->create('famille', null, 'hash', RoleSet::none(), [], [], 'fr');

        self::assertTrue($this->repository->usernameExists('famille'));
        self::assertFalse($this->repository->usernameExists('inconnu'));
    }

    #[Test]
    public function allReturnsEveryUserOrderedByUsername(): void
    {
        $this->repository->create('zoe', null, 'hash', RoleSet::none(), [], [], 'fr');
        $this->repository->create('alice', null, 'hash', RoleSet::none(), [], [], 'fr');

        $usernames = array_map(static fn ($user) => $user->username, $this->repository->all());

        self::assertSame(['alice', 'zoe'], $usernames);
    }

    #[Test]
    public function updateChangesEmailRolesTagsAndLocale(): void
    {
        $user = $this->repository->create('famille', null, 'hash', RoleSet::none(), [], [], 'fr');

        $this->repository->update(
            $user->id,
            'new@example.test',
            RoleSet::fromRoles(Role::Admin),
            ['Jeunesse'],
            [],
            'en',
        );

        $updated = $this->repository->findById($user->id);

        self::assertSame('new@example.test', $updated->email);
        self::assertTrue($updated->hasRole(Role::Admin));
        self::assertSame(['Jeunesse'], $updated->allowedTags);
        self::assertSame('en', $updated->locale);
    }

    #[Test]
    public function updatePasswordChangesOnlyTheHash(): void
    {
        $user = $this->repository->create('famille', null, 'old-hash', RoleSet::none(), [], [], 'fr');

        $this->repository->updatePassword($user->id, 'new-hash');

        self::assertSame('new-hash', $this->repository->findById($user->id)->passwordHash);
    }

    #[Test]
    public function deleteRemovesTheUser(): void
    {
        $user = $this->repository->create('famille', null, 'hash', RoleSet::none(), [], [], 'fr');

        $this->repository->delete($user->id);

        self::assertNull($this->repository->findById($user->id));
    }

    #[Test]
    public function countAdminsCountsOnlyUsersWithTheAdminRole(): void
    {
        $this->repository->create('admin1', null, 'hash', RoleSet::fromRoles(Role::Admin), [], [], 'fr');
        $this->repository->create('admin2', null, 'hash', RoleSet::fromRoles(Role::Admin, Role::Download), [], [], 'fr');
        $this->repository->create('user1', null, 'hash', RoleSet::fromRoles(Role::Download), [], [], 'fr');

        self::assertSame(2, $this->repository->countAdmins());
    }
}
