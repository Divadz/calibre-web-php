<?php

declare(strict_types=1);

namespace App\Tests\Kobo;

use App\Kobo\SyncToken;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SyncTokenTest extends TestCase
{
    #[Test]
    public function decodingANullOrEmptyHeaderReturnsEmpty(): void
    {
        self::assertNull(SyncToken::decode(null)->booksLastModified);
        self::assertNull(SyncToken::decode('')->booksLastModified);
    }

    #[Test]
    public function decodingGarbageDoesNotThrowAndReturnsEmpty(): void
    {
        self::assertNull(SyncToken::decode('not-valid-base64-or-json!!!')->booksLastModified);
    }

    #[Test]
    public function decodingValidBase64WithNonJsonContentReturnsEmpty(): void
    {
        $header = base64_encode('this is not json');

        self::assertNull(SyncToken::decode($header)->booksLastModified);
    }

    #[Test]
    public function decodingValidBase64WithNonObjectJsonReturnsEmpty(): void
    {
        $header = base64_encode('"just a string"');

        self::assertNull(SyncToken::decode($header)->booksLastModified);
    }

    #[Test]
    public function itRoundTripsThroughEncodeAndDecode(): void
    {
        $timestamp = new DateTimeImmutable('2026-01-15T10:30:00+00:00');
        $token = SyncToken::empty()->withBooksLastModified($timestamp);

        $decoded = SyncToken::decode($token->encode());

        self::assertEquals($timestamp, $decoded->booksLastModified);
    }

    #[Test]
    public function withersPreserveOtherFields(): void
    {
        $modified = new DateTimeImmutable('2026-01-15T10:00:00+00:00');
        $created = new DateTimeImmutable('2026-01-10T10:00:00+00:00');

        $token = SyncToken::empty()
            ->withBooksLastModified($modified)
            ->withBooksLastCreated($created);

        self::assertEquals($modified, $token->booksLastModified);
        self::assertEquals($created, $token->booksLastCreated);
    }

    #[Test]
    public function anUnknownFieldInThePayloadIsIgnoredWithoutError(): void
    {
        $payload = base64_encode(json_encode(['unexpectedField' => 'value', 'booksLastModified' => '2026-01-01T00:00:00+00:00']));

        $token = SyncToken::decode($payload);

        self::assertEquals(new DateTimeImmutable('2026-01-01T00:00:00+00:00'), $token->booksLastModified);
    }

    #[Test]
    public function aMalformedDateStringInThePayloadIsIgnoredWithoutError(): void
    {
        $payload = base64_encode(json_encode(['booksLastModified' => 'not-a-date']));

        self::assertNull(SyncToken::decode($payload)->booksLastModified);
    }
}
