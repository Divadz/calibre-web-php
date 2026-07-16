<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    #[Test]
    public function postReturnsAScalarValue(): void
    {
        $request = Request::create('POST', '/login', post: ['username' => 'famille']);

        self::assertSame('famille', $request->post('username'));
    }

    #[Test]
    public function postReturnsTheDefaultWhenMissingOrNonScalar(): void
    {
        $request = Request::create('POST', '/', post: ['roles' => ['1', '2']]);

        self::assertSame('fallback', $request->post('missing', 'fallback'));
        self::assertNull($request->post('roles'));
    }

    #[Test]
    public function cookieReturnsTheStoredValue(): void
    {
        $request = Request::create('GET', '/', cookies: ['remember_me' => 'abc']);

        self::assertSame('abc', $request->cookie('remember_me'));
        self::assertNull($request->cookie('missing'));
    }

    #[Test]
    public function headerLookupIsCaseInsensitive(): void
    {
        $request = Request::create('GET', '/', headers: ['Authorization' => 'Basic xyz']);

        self::assertSame('Basic xyz', $request->header('authorization'));
        self::assertSame('Basic xyz', $request->header('AUTHORIZATION'));
    }

    #[Test]
    public function basicAuthCredentialsDecodesAValidHeader(): void
    {
        $encoded = base64_encode('famille:secret');
        $request = Request::create('GET', '/', headers: ['Authorization' => "Basic {$encoded}"]);

        self::assertSame(['famille', 'secret'], $request->basicAuthCredentials());
    }

    #[Test]
    public function basicAuthCredentialsReturnsNullWithoutTheHeader(): void
    {
        self::assertNull(Request::create('GET', '/')->basicAuthCredentials());
    }

    #[Test]
    public function basicAuthCredentialsReturnsNullForANonBasicScheme(): void
    {
        $request = Request::create('GET', '/', headers: ['Authorization' => 'Bearer abc']);

        self::assertNull($request->basicAuthCredentials());
    }

    #[Test]
    public function basicAuthCredentialsReturnsNullForMalformedBase64(): void
    {
        $request = Request::create('GET', '/', headers: ['Authorization' => 'Basic not-valid-base64!!!']);

        self::assertNull($request->basicAuthCredentials());
    }
}
