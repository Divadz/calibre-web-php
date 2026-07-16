<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Auth\RoleSet;
use App\Auth\User;
use App\Http\HttpException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthContextTest extends TestCase
{
    private function user(RoleSet $roles): User
    {
        return new User(1, 'famille', null, 'hash', $roles, [], [], 'fr');
    }

    #[Test]
    public function anonymousHasNoUser(): void
    {
        $context = AuthContext::anonymous();

        self::assertFalse($context->isAuthenticated());
        self::assertNull($context->user());
    }

    #[Test]
    public function requireLoginReturnsTheUserWhenAuthenticated(): void
    {
        $user = $this->user(RoleSet::none());
        $context = new AuthContext($user);

        self::assertSame($user, $context->requireLogin());
    }

    #[Test]
    public function requireLoginThrowsUnauthorizedWhenAnonymous(): void
    {
        $this->expectException(HttpException::class);
        AuthContext::anonymous()->requireLogin();
    }

    #[Test]
    public function requireLoginThrowsWith401(): void
    {
        try {
            AuthContext::anonymous()->requireLogin();
            self::fail('Une exception aurait dû être levée.');
        } catch (HttpException $exception) {
            self::assertSame(401, $exception->statusCode());
        }
    }

    #[Test]
    public function requireRoleSucceedsWhenTheUserHasIt(): void
    {
        $context = new AuthContext($this->user(RoleSet::fromRoles(Role::Admin)));

        self::assertTrue($context->requireRole(Role::Admin)->isAdmin());
    }

    #[Test]
    public function requireRoleThrowsForbiddenWhenTheUserLacksIt(): void
    {
        $context = new AuthContext($this->user(RoleSet::fromRoles(Role::Download)));

        try {
            $context->requireRole(Role::Admin);
            self::fail('Une exception aurait dû être levée.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->statusCode());
        }
    }

    #[Test]
    public function requireRoleThrowsUnauthorizedWhenAnonymous(): void
    {
        try {
            AuthContext::anonymous()->requireRole(Role::Admin);
            self::fail('Une exception aurait dû être levée.');
        } catch (HttpException $exception) {
            self::assertSame(401, $exception->statusCode());
        }
    }
}
