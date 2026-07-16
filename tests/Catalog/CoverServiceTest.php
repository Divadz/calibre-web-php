<?php

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\CoverService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CoverServiceTest extends TestCase
{
    private string $libraryDir;

    private string $cacheDir;

    private string $placeholder;

    protected function setUp(): void
    {
        $this->libraryDir = sys_get_temp_dir() . '/cover-test-lib-' . uniqid();
        $this->cacheDir = sys_get_temp_dir() . '/cover-test-cache-' . uniqid();
        $this->placeholder = sys_get_temp_dir() . '/cover-test-placeholder-' . uniqid() . '.jpg';

        mkdir($this->libraryDir . '/Author/Book With Cover', 0775, true);
        mkdir($this->libraryDir . '/Author/Book Without Cover', 0775, true);

        $image = imagecreatetruecolor(400, 600);
        imagejpeg($image, $this->libraryDir . '/Author/Book With Cover/cover.jpg');
        imagedestroy($image);

        $placeholderImage = imagecreatetruecolor(10, 10);
        imagejpeg($placeholderImage, $this->placeholder);
        imagedestroy($placeholderImage);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->libraryDir);
        $this->removeDirectory($this->cacheDir);
        @unlink($this->placeholder);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }

    private function service(): CoverService
    {
        return new CoverService($this->libraryDir, $this->cacheDir, $this->placeholder);
    }

    #[Test]
    public function originalPathReturnsTheCoverWhenPresent(): void
    {
        $path = $this->service()->originalPath('Author/Book With Cover', true);

        self::assertNotNull($path);
        self::assertFileExists($path);
    }

    #[Test]
    public function originalPathReturnsNullWhenHasCoverIsFalse(): void
    {
        self::assertNull($this->service()->originalPath('Author/Book Without Cover', false));
    }

    #[Test]
    public function originalPathReturnsNullWhenTheFileIsMissingDespiteHasCoverFlag(): void
    {
        self::assertNull($this->service()->originalPath('Author/Book Without Cover', true));
    }

    #[Test]
    public function thumbnailPathGeneratesAResizedJpegSmallerThanTheOriginal(): void
    {
        $thumbnailPath = $this->service()->thumbnailPath(1, 'Author/Book With Cover', true, 100);

        self::assertFileExists($thumbnailPath);
        [$width, $height] = getimagesize($thumbnailPath);
        self::assertLessThanOrEqual(100, $width);
        self::assertLessThanOrEqual(100, $height);
    }

    #[Test]
    public function thumbnailPathReusesTheCachedFileOnSubsequentCalls(): void
    {
        $service = $this->service();
        $first = $service->thumbnailPath(1, 'Author/Book With Cover', true, 100);
        $mtime = filemtime($first);

        clearstatcache();
        $second = $service->thumbnailPath(1, 'Author/Book With Cover', true, 100);

        self::assertSame($first, $second);
        self::assertSame($mtime, filemtime($second));
    }

    #[Test]
    public function thumbnailPathFallsBackToThePlaceholderWhenThereIsNoCover(): void
    {
        $path = $this->service()->thumbnailPath(2, 'Author/Book Without Cover', false, 100);

        self::assertSame($this->placeholder, $path);
    }
}
