<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Config\Config;
use App\Logging\LoggerFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LoggerFactoryTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/calibre-web-php-logger-test-' . uniqid();
        mkdir($this->projectRoot);
        file_put_contents($this->projectRoot . '/.env', "APP_DEBUG=true\n");
    }

    protected function tearDown(): void
    {
        $logDir = $this->projectRoot . '/var/logs';
        foreach (glob($logDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($logDir);
        @rmdir($this->projectRoot . '/var');
        @unlink($this->projectRoot . '/.env');
        @rmdir($this->projectRoot);
    }

    #[Test]
    public function itCreatesTheLogDirectoryAndWritesAnEntry(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);
        $logger = LoggerFactory::create($config, 'test-channel');

        $logger->info('hello from the test suite');

        self::assertDirectoryExists($this->projectRoot . '/var/logs');

        $files = glob($this->projectRoot . '/var/logs/*.log');
        self::assertNotEmpty($files);
        self::assertStringContainsString('hello from the test suite', file_get_contents($files[0]));
    }
}
