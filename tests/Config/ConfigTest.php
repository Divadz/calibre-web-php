<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Config\Config;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfigTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/calibre-web-php-config-test-' . uniqid();
        mkdir($this->projectRoot);

        file_put_contents(
            $this->projectRoot . '/.env',
            <<<ENV
            APP_ENV=production
            APP_DEBUG=false
            APP_SECRET=test-secret
            EMPTY_VALUE=
            TRUE_LIKE=1
            FALSE_LIKE=0
            ENV,
        );
    }

    protected function tearDown(): void
    {
        @unlink($this->projectRoot . '/.env');
        @rmdir($this->projectRoot);
    }

    #[Test]
    public function itReadsValuesFromTheEnvFile(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertSame('test-secret', $config->get('APP_SECRET'));
    }

    #[Test]
    public function itReturnsTheDefaultWhenKeyIsMissing(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertSame('fallback', $config->get('DOES_NOT_EXIST', 'fallback'));
        self::assertNull($config->get('DOES_NOT_EXIST'));
    }

    #[Test]
    public function getRequiredThrowsWhenTheKeyIsMissingOrEmpty(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        $this->expectException(RuntimeException::class);
        $config->getRequired('EMPTY_VALUE');
    }

    #[Test]
    public function getRequiredReturnsTheValueWhenPresent(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertSame('test-secret', $config->getRequired('APP_SECRET'));
    }

    #[Test]
    public function itParsesBooleanValues(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertTrue($config->getBool('TRUE_LIKE'));
        self::assertFalse($config->getBool('FALSE_LIKE'));
        self::assertTrue($config->getBool('DOES_NOT_EXIST', true));
    }

    #[Test]
    public function isDebugAndIsProductionReflectTheEnvFile(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertFalse($config->isDebug());
        self::assertTrue($config->isProduction());
    }

    #[Test]
    public function resolvePathPrependsTheProjectRootForRelativePaths(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertSame(
            $this->projectRoot . DIRECTORY_SEPARATOR . 'var/app.db',
            $config->resolvePath('var/app.db'),
        );
    }

    #[Test]
    public function resolvePathLeavesAbsolutePathsUnchanged(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertSame('/absolute/unix/path.db', $config->resolvePath('/absolute/unix/path.db'));
        self::assertSame('C:\\absolute\\windows\\path.db', $config->resolvePath('C:\\absolute\\windows\\path.db'));
    }

    #[Test]
    public function projectRootReturnsTheGivenRoot(): void
    {
        $config = Config::fromEnvFile($this->projectRoot);

        self::assertSame($this->projectRoot, $config->projectRoot());
    }
}
