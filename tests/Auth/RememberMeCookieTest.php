<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\RememberMeCookie;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RememberMeCookieTest extends TestCase
{
    #[Test]
    public function itRoundTripsASignedCookie(): void
    {
        $cookie = new RememberMeCookie('super-secret');

        $value = $cookie->sign('selector-1', 'validator-1');
        $parsed = $cookie->parse($value);

        self::assertSame(['sessionKey' => 'selector-1', 'validator' => 'validator-1'], $parsed);
    }

    #[Test]
    public function itRejectsATamperedCookie(): void
    {
        $cookie = new RememberMeCookie('super-secret');

        $value = $cookie->sign('selector-1', 'validator-1');
        $tampered = str_replace('selector-1', 'selector-2', $value);

        self::assertNull($cookie->parse($tampered));
    }

    #[Test]
    public function itRejectsACookieSignedWithADifferentSecret(): void
    {
        $signed = (new RememberMeCookie('secret-a'))->sign('selector-1', 'validator-1');

        self::assertNull((new RememberMeCookie('secret-b'))->parse($signed));
    }

    #[Test]
    public function itRejectsAMalformedCookie(): void
    {
        $cookie = new RememberMeCookie('super-secret');

        self::assertNull($cookie->parse('not-a-valid-cookie'));
        self::assertNull($cookie->parse(''));
    }
}
