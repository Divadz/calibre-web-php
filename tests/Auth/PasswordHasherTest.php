<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\PasswordHasher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    #[Test]
    public function itVerifiesACorrectPassword(): void
    {
        $hasher = new PasswordHasher();
        $hash = $hasher->hash('correct horse battery staple');

        self::assertTrue($hasher->verify('correct horse battery staple', $hash));
    }

    #[Test]
    public function itRejectsAnIncorrectPassword(): void
    {
        $hasher = new PasswordHasher();
        $hash = $hasher->hash('correct horse battery staple');

        self::assertFalse($hasher->verify('wrong password', $hash));
    }

    #[Test]
    public function itProducesAnArgon2idHash(): void
    {
        $hasher = new PasswordHasher();

        self::assertStringStartsWith('$argon2id$', $hasher->hash('anything'));
    }

    #[Test]
    public function itDoesNotNeedRehashRightAfterHashing(): void
    {
        $hasher = new PasswordHasher();

        self::assertFalse($hasher->needsRehash($hasher->hash('anything')));
    }
}
