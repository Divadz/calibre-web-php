<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AuthService;
use App\Auth\PasswordHasher;
use App\Auth\RemoteAuthTokenRepository;
use App\Auth\RemoteLoginService;
use App\Auth\RoleSet;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Tests\Support\InMemoryDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RemoteLoginServiceTest extends TestCase
{
    private RemoteLoginService $remoteLogin;

    private RemoteAuthTokenRepository $tokens;

    private int $userId;

    protected function setUp(): void
    {
        $pdo = InMemoryDatabase::migrated();
        $users = new UserRepository($pdo);
        $this->tokens = new RemoteAuthTokenRepository($pdo);
        $auth = new AuthService($users, new SessionRepository($pdo), new PasswordHasher());

        $this->userId = $users->create('famille', null, 'hash', RoleSet::none(), [], [], 'fr')->id;
        $this->remoteLogin = new RemoteLoginService($this->tokens, $users, $auth);
    }

    #[Test]
    public function consumeReturnsNullBeforeVerification(): void
    {
        $token = $this->remoteLogin->generate();

        self::assertNull($this->remoteLogin->consume($token));
    }

    #[Test]
    public function theFullFlowGrantsASessionAfterVerification(): void
    {
        $token = $this->remoteLogin->generate();

        $verified = $this->remoteLogin->verify($token, $this->userId);
        self::assertTrue($verified);

        $session = $this->remoteLogin->consume($token);

        self::assertNotNull($session);
        self::assertSame('famille', $session->user->username);
    }

    #[Test]
    public function aTokenCanOnlyBeConsumedOnce(): void
    {
        $token = $this->remoteLogin->generate();
        $this->remoteLogin->verify($token, $this->userId);

        self::assertNotNull($this->remoteLogin->consume($token));
        self::assertNull($this->remoteLogin->consume($token));
    }

    #[Test]
    public function verifyFailsForAnUnknownToken(): void
    {
        self::assertFalse($this->remoteLogin->verify('does-not-exist', $this->userId));
    }

    #[Test]
    public function verifyFailsForAnExpiredToken(): void
    {
        $token = 'expired-token';
        $this->tokens->create($token, new DateTimeImmutable('-1 minute'));

        self::assertFalse($this->remoteLogin->verify($token, $this->userId));
    }

    #[Test]
    public function verifyFailsWhenAlreadyVerified(): void
    {
        $token = $this->remoteLogin->generate();
        self::assertTrue($this->remoteLogin->verify($token, $this->userId));

        self::assertFalse($this->remoteLogin->verify($token, $this->userId));
    }

    #[Test]
    public function consumeReturnsNullForAnExpiredButVerifiedToken(): void
    {
        $token = 'about-to-expire';
        $this->tokens->create($token, new DateTimeImmutable('+1 second'));
        $this->remoteLogin->verify($token, $this->userId);

        sleep(2);

        self::assertNull($this->remoteLogin->consume($token));
    }
}
