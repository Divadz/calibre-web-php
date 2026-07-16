<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AuthContextResolver;
use App\Auth\AuthService;
use App\Auth\PasswordHasher;
use App\Auth\RememberMeCookie;
use App\Auth\RoleSet;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Http\Request;
use App\Tests\Support\InMemoryDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthContextResolverTest extends TestCase
{
    private AuthService $auth;

    private RememberMeCookie $rememberMeCookie;

    protected function setUp(): void
    {
        $pdo = InMemoryDatabase::migrated();
        $users = new UserRepository($pdo);
        $this->auth = new AuthService($users, new SessionRepository($pdo), new PasswordHasher(), enforceIpFingerprint: false);
        $this->rememberMeCookie = new RememberMeCookie('test-secret');

        $users->create('famille', null, (new PasswordHasher())->hash('secret'), RoleSet::none(), [], [], 'fr');
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function resolver(): AuthContextResolver
    {
        return new AuthContextResolver($this->auth, $this->rememberMeCookie);
    }

    #[Test]
    public function itReturnsAnonymousWithNoSignal(): void
    {
        $context = $this->resolver()->resolve(Request::create('GET', '/'));

        self::assertFalse($context->isAuthenticated());
    }

    #[Test]
    public function itResolvesFromAnActivePhpSession(): void
    {
        $session = $this->auth->login('famille', 'secret');
        $_SESSION['session_key'] = $session->sessionKey;
        $_SESSION['validator'] = $session->validator;

        $context = $this->resolver()->resolve(Request::create('GET', '/'));

        self::assertTrue($context->isAuthenticated());
        self::assertSame('famille', $context->user()->username);
    }

    #[Test]
    public function itClearsAnInvalidPhpSession(): void
    {
        $_SESSION['session_key'] = 'bogus';
        $_SESSION['validator'] = 'bogus';

        $this->resolver()->resolve(Request::create('GET', '/'));

        self::assertArrayNotHasKey('session_key', $_SESSION);
    }

    #[Test]
    public function itResolvesFromARememberMeCookieAndRepopulatesTheSession(): void
    {
        $session = $this->auth->login('famille', 'secret');
        $cookieValue = $this->rememberMeCookie->sign($session->sessionKey, $session->validator);

        $context = $this->resolver()->resolve(
            Request::create('GET', '/', cookies: ['remember_me' => $cookieValue]),
        );

        self::assertTrue($context->isAuthenticated());
        self::assertSame($session->sessionKey, $_SESSION['session_key']);
    }

    #[Test]
    public function itResolvesFromBasicAuthWithoutTouchingTheSession(): void
    {
        $encoded = base64_encode('famille:secret');

        $context = $this->resolver()->resolve(
            Request::create('GET', '/', headers: ['Authorization' => "Basic {$encoded}"]),
        );

        self::assertTrue($context->isAuthenticated());
        self::assertArrayNotHasKey('session_key', $_SESSION);
    }

    #[Test]
    public function phpSessionTakesPriorityOverRememberCookie(): void
    {
        $sessionA = $this->auth->login('famille', 'secret');
        $_SESSION['session_key'] = $sessionA->sessionKey;
        $_SESSION['validator'] = $sessionA->validator;

        // Un cookie remember-me valide mais différent est aussi présent : la session doit gagner.
        $sessionB = $this->auth->login('famille', 'secret');
        $cookieValue = $this->rememberMeCookie->sign($sessionB->sessionKey, $sessionB->validator);

        $this->resolver()->resolve(Request::create('GET', '/', cookies: ['remember_me' => $cookieValue]));

        self::assertSame($sessionA->sessionKey, $_SESSION['session_key']);
    }
}
