<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AuthService;
use App\Auth\PasswordHasher;
use App\Auth\RoleSet;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Tests\Support\InMemoryDatabase;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthServiceTest extends TestCase
{
    private PDO $pdo;

    private UserRepository $users;

    private SessionRepository $sessions;

    private PasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->pdo = InMemoryDatabase::migrated();
        $this->users = new UserRepository($this->pdo);
        $this->sessions = new SessionRepository($this->pdo);
        $this->hasher = new PasswordHasher();

        $this->users->create('famille', null, $this->hasher->hash('secret'), RoleSet::none(), [], [], 'fr');
    }

    private function service(bool $enforceIpFingerprint = true): AuthService
    {
        return new AuthService($this->users, $this->sessions, $this->hasher, $enforceIpFingerprint);
    }

    #[Test]
    public function loginSucceedsWithCorrectCredentialsAndCreatesASession(): void
    {
        $result = $this->service()->login('famille', 'secret');

        self::assertNotNull($result);
        self::assertSame('famille', $result->user->username);
        self::assertNotNull($this->sessions->findByKey($result->sessionKey));
    }

    #[Test]
    public function loginFailsWithAWrongPassword(): void
    {
        self::assertNull($this->service()->login('famille', 'wrong'));
    }

    #[Test]
    public function loginFailsWithAnUnknownUsername(): void
    {
        self::assertNull($this->service()->login('inconnu', 'secret'));
    }

    #[Test]
    public function resolveFromTokenReturnsTheUserForAValidToken(): void
    {
        $session = $this->service()->login('famille', 'secret', 'fingerprint-a');

        $user = $this->service()->resolveFromToken($session->sessionKey, $session->validator, 'fingerprint-a');

        self::assertNotNull($user);
        self::assertSame('famille', $user->username);
    }

    #[Test]
    public function resolveFromTokenRejectsAWrongValidator(): void
    {
        $session = $this->service()->login('famille', 'secret');

        self::assertNull($this->service()->resolveFromToken($session->sessionKey, 'wrong-validator', null));
    }

    #[Test]
    public function resolveFromTokenRejectsAnExpiredSession(): void
    {
        $userId = $this->users->findByUsername('famille')->id;
        $this->sessions->create($userId, 'sel', hash('sha256', 'val'), null, new DateTimeImmutable('-1 hour'));

        self::assertNull($this->service()->resolveFromToken('sel', 'val', null));
    }

    #[Test]
    public function resolveFromTokenRejectsAMismatchedFingerprintWhenEnforced(): void
    {
        $session = $this->service(enforceIpFingerprint: true)->login('famille', 'secret', 'fingerprint-a');

        $user = $this->service(true)->resolveFromToken($session->sessionKey, $session->validator, 'fingerprint-b');

        self::assertNull($user);
    }

    #[Test]
    public function resolveFromTokenIgnoresFingerprintMismatchWhenNotEnforced(): void
    {
        $session = $this->service(enforceIpFingerprint: true)->login('famille', 'secret', 'fingerprint-a');

        $user = $this->service(false)->resolveFromToken($session->sessionKey, $session->validator, 'fingerprint-b');

        self::assertNotNull($user);
    }

    #[Test]
    public function resolveFromBasicAuthValidatesCredentialsWithoutCreatingASession(): void
    {
        $user = $this->service()->resolveFromBasicAuth('famille', 'secret');

        self::assertNotNull($user);
        self::assertSame('famille', $user->username);

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM user_sessions')->fetchColumn();
        self::assertSame(0, $count);
    }

    #[Test]
    public function resolveFromBasicAuthRejectsWrongCredentials(): void
    {
        self::assertNull($this->service()->resolveFromBasicAuth('famille', 'wrong'));
    }

    #[Test]
    public function logoutInvalidatesTheSession(): void
    {
        $session = $this->service()->login('famille', 'secret');
        self::assertNotNull($this->service()->resolveFromToken($session->sessionKey, $session->validator, null));

        $this->service()->logout($session->sessionKey);

        self::assertNull($this->service()->resolveFromToken($session->sessionKey, $session->validator, null));
    }

    #[Test]
    public function resolveFromTokenRenewsASessionCloseToExpiry(): void
    {
        $userId = $this->users->findByUsername('famille')->id;
        $this->sessions->create($userId, 'sel', hash('sha256', 'val'), null, new DateTimeImmutable('+1 hour'));

        $this->service()->resolveFromToken('sel', 'val', null);

        $renewed = $this->sessions->findByKey('sel');
        self::assertGreaterThan(new DateTimeImmutable('+2 days'), $renewed->expiresAt);
    }

    #[Test]
    public function fingerprintIsStableForTheSameInputs(): void
    {
        $a = AuthService::fingerprint('127.0.0.1', 'Mozilla/5.0');
        $b = AuthService::fingerprint('127.0.0.1', 'Mozilla/5.0');
        $c = AuthService::fingerprint('127.0.0.2', 'Mozilla/5.0');

        self::assertSame($a, $b);
        self::assertNotSame($a, $c);
    }
}
