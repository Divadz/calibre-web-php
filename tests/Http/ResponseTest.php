<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    #[Test]
    public function htmlDefaultsToStatus200AndHtmlContentType(): void
    {
        $response = Response::html('<p>hi</p>');

        self::assertSame(200, $response->statusCode());
        self::assertSame('<p>hi</p>', $response->body());
        self::assertSame('text/html; charset=utf-8', $response->headers()['Content-Type']);
    }

    #[Test]
    public function htmlAcceptsACustomStatusCode(): void
    {
        $response = Response::html('not found', 404);

        self::assertSame(404, $response->statusCode());
    }

    #[Test]
    public function textUsesThePlainTextContentType(): void
    {
        $response = Response::text('plain');

        self::assertSame('text/plain; charset=utf-8', $response->headers()['Content-Type']);
        self::assertSame('plain', $response->body());
    }

    #[Test]
    public function jsonEncodesTheGivenDataAndSetsTheJsonContentType(): void
    {
        $response = Response::json(['ok' => true, 'count' => 2]);

        self::assertSame('application/json; charset=utf-8', $response->headers()['Content-Type']);
        self::assertSame(['ok' => true, 'count' => 2], json_decode($response->body(), true));
    }

    #[Test]
    public function jsonKeepsUnicodeCharactersUnescaped(): void
    {
        $response = Response::json(['title' => 'Éléphant']);

        self::assertStringContainsString('Éléphant', $response->body());
    }
}
