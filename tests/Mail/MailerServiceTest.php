<?php

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\MailerService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailerServiceTest extends TestCase
{
    #[Test]
    public function itIsNotConfiguredWithoutHostOrUsername(): void
    {
        self::assertFalse((new MailerService(null, null, null, null, '', 'a@b.c', 'App'))->isConfigured());
        self::assertFalse((new MailerService('smtp.example.test', 587, null, null, '', 'a@b.c', 'App'))->isConfigured());
        self::assertFalse((new MailerService('smtp.example.test', 587, '', 'pass', '', 'a@b.c', 'App'))->isConfigured());
    }

    #[Test]
    public function itIsConfiguredWithHostAndUsername(): void
    {
        $service = new MailerService('smtp.example.test', 587, 'user@example.test', 'pass', 'tls', 'a@b.c', 'App');

        self::assertTrue($service->isConfigured());
    }

    #[Test]
    public function sendAttachmentThrowsWhenNotConfigured(): void
    {
        $service = new MailerService(null, null, null, null, '', 'a@b.c', 'App');

        $this->expectException(RuntimeException::class);
        $service->sendAttachment('to@example.test', 'subject', 'body', __FILE__, 'test.txt');
    }
}
