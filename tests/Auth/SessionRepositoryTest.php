<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\RoleSet;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Tests\Support\InMemoryDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SessionRepositoryTest extends TestCase
{
    private SessionRepository $sessions;

    private int $userId;

    protected function setUp(): void
    {
        $pdo = InMemoryDatabase::migrated();
        $this->sessions = new SessionRepository($pdo);
        $this->userId = (new UserRepository($pdo))
            ->create('famille', null, 'hash', RoleSet::none(), [], [], 'fr')
            ->id;
    }

    #[Test]
    public function itCreatesAndFindsASessionByKey(): void
    {
        $expiresAt = new DateTimeImmutable('+30 days');

        $this->sessions->create($this->userId, 'selector-1', 'hashed-validator', '127.0.0.1', $expiresAt);

        $session = $this->sessions->findByKey('selector-1');

        self::assertNotNull($session);
        self::assertSame($this->userId, $session->userId);
        self::assertSame('hashed-validator', $session->randomHash);
        self::assertSame('127.0.0.1', $session->ipFingerprint);
    }

    #[Test]
    public function findByKeyReturnsNullWhenMissing(): void
    {
        self::assertNull($this->sessions->findByKey('does-not-exist'));
    }

    #[Test]
    public function isExpiredReflectsTheStoredExpiryDate(): void
    {
        $this->sessions->create($this->userId, 'past', 'x', null, new DateTimeImmutable('-1 day'));
        $this->sessions->create($this->userId, 'future', 'x', null, new DateTimeImmutable('+1 day'));

        self::assertTrue($this->sessions->findByKey('past')->isExpired());
        self::assertFalse($this->sessions->findByKey('future')->isExpired());
    }

    #[Test]
    public function matchesValidatorComparesTheHashedValue(): void
    {
        $this->sessions->create($this->userId, 'selector', hash('sha256', 'secret-validator'), null, new DateTimeImmutable('+1 day'));

        $session = $this->sessions->findByKey('selector');

        self::assertTrue($session->matchesValidator('secret-validator'));
        self::assertFalse($session->matchesValidator('wrong-validator'));
    }

    #[Test]
    public function deleteByKeyRemovesTheSession(): void
    {
        $this->sessions->create($this->userId, 'selector', 'x', null, new DateTimeImmutable('+1 day'));

        $this->sessions->deleteByKey('selector');

        self::assertNull($this->sessions->findByKey('selector'));
    }

    #[Test]
    public function extendExpiryUpdatesTheExpiryDate(): void
    {
        $this->sessions->create($this->userId, 'selector', 'x', null, new DateTimeImmutable('+1 day'));

        $newExpiry = new DateTimeImmutable('+60 days');
        $this->sessions->extendExpiry('selector', $newExpiry);

        self::assertEquals(
            $newExpiry->format(DATE_ATOM),
            $this->sessions->findByKey('selector')->expiresAt->format(DATE_ATOM),
        );
    }

    #[Test]
    public function deleteExpiredRemovesOnlyExpiredSessions(): void
    {
        $this->sessions->create($this->userId, 'past', 'x', null, new DateTimeImmutable('-1 day'));
        $this->sessions->create($this->userId, 'future', 'x', null, new DateTimeImmutable('+1 day'));

        $deletedCount = $this->sessions->deleteExpired();

        self::assertSame(1, $deletedCount);
        self::assertNull($this->sessions->findByKey('past'));
        self::assertNotNull($this->sessions->findByKey('future'));
    }
}
