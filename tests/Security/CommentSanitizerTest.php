<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\CommentSanitizer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CommentSanitizerTest extends TestCase
{
    private CommentSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new CommentSanitizer();
    }

    #[Test]
    public function stripsScriptTags(): void
    {
        $out = $this->sanitizer->sanitize('<p>Bonjour</p><script>alert(1)</script>');

        self::assertStringNotContainsString('<script', $out);
        self::assertStringNotContainsString('alert(1)', $out);
        self::assertStringContainsString('Bonjour', $out);
    }

    #[Test]
    public function stripsEventHandlerAttributes(): void
    {
        $out = $this->sanitizer->sanitize('<img src="x" onerror="alert(1)"><b onclick="steal()">gras</b>');

        self::assertStringNotContainsString('onerror', $out);
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringNotContainsString('alert(1)', $out);
    }

    #[Test]
    public function dropsJavascriptLinkScheme(): void
    {
        $out = $this->sanitizer->sanitize('<a href="javascript:alert(1)">clic</a>');

        self::assertStringNotContainsString('javascript:', $out);
        self::assertStringContainsString('clic', $out);
    }

    #[Test]
    public function keepsSafeFormatting(): void
    {
        $out = $this->sanitizer->sanitize('<p>Un <strong>résumé</strong> avec <em>emphase</em> et un <a href="https://example.test">lien</a>.</p>');

        self::assertStringContainsString('<strong>', $out);
        self::assertStringContainsString('<em>', $out);
        self::assertStringContainsString('href="https://example.test"', $out);
        self::assertStringContainsString('résumé', $out);
    }

    #[Test]
    public function returnsEmptyStringForNullOrBlank(): void
    {
        self::assertSame('', $this->sanitizer->sanitize(null));
        self::assertSame('', $this->sanitizer->sanitize('   '));
    }

    #[Test]
    public function toPlainTextStripsMarkupAndNormalisesWhitespace(): void
    {
        $text = $this->sanitizer->toPlainText("<p>Ligne&nbsp;un</p>\n\n<p>Ligne <strong>deux</strong></p>");

        self::assertSame('Ligne un Ligne deux', $text);
        self::assertStringNotContainsString('<', $text);
    }

    #[Test]
    public function toPlainTextHandlesNull(): void
    {
        self::assertSame('', $this->sanitizer->toPlainText(null));
    }
}
