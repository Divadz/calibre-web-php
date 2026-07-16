<?php

declare(strict_types=1);

namespace App\Upload;

use App\Catalog\BookMetadata;
use PharData;
use Throwable;
use ZipArchive;

/**
 * Extracteur de bandes dessinées CBZ (ZIP) et CBT (TAR), cahier des charges §6.3. Lit ComicInfo.xml
 * s'il est présent (délégué à {@see ComicInfoParser}) et retient la première image de l'archive
 * comme couverture. CBR/CB7 sont hors périmètre MVP (nécessitent un binaire externe, §6.3 / Lot 5).
 */
final class ComicMetadataExtractor implements MetadataExtractor
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    public function __construct(
        private readonly ComicInfoParser $parser = new ComicInfoParser(),
    ) {
    }

    /** @return list<string> */
    public function supportedExtensions(): array
    {
        return ['cbz', 'cbt'];
    }

    public function extract(string $filePath, string $fallbackTitle): ExtractedMetadata
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        try {
            /** @var array{names: list<string>, read: callable(string): (string|false)} $archive */
            $archive = $extension === 'cbt' ? $this->openTar($filePath) : $this->openZip($filePath);
        } catch (Throwable) {
            return new ExtractedMetadata(BookMetadata::create(title: $fallbackTitle));
        }

        $metadata = $this->readComicInfo($archive, $fallbackTitle);
        $coverData = $this->readCover($archive);

        return new ExtractedMetadata($metadata, $coverData);
    }

    /** @return array{names: list<string>, read: callable(string): (string|false)} */
    private function openZip(string $filePath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new \RuntimeException('Archive CBZ illisible.');
        }

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }

        return [
            'names' => $names,
            'read' => static fn (string $name): string|false => $zip->getFromName($name),
        ];
    }

    /** @return array{names: list<string>, read: callable(string): (string|false)} */
    private function openTar(string $filePath): array
    {
        $phar = new PharData($filePath);
        // Les entrées sont nommées "phar://{getPath()}/{chemin interne}" : on retire ce préfixe.
        $prefix = 'phar://' . $phar->getPath() . '/';

        $names = [];
        /** @var \PharFileInfo $file */
        foreach (new \RecursiveIteratorIterator($phar) as $file) {
            $names[] = str_starts_with($file->getPathname(), $prefix)
                ? substr($file->getPathname(), strlen($prefix))
                : $file->getFilename();
        }

        return [
            'names' => $names,
            'read' => static function (string $name) use ($filePath): string|false {
                try {
                    return (new PharData($filePath))[$name]->getContent();
                } catch (Throwable) {
                    return false;
                }
            },
        ];
    }

    /**
     * @param array{names: list<string>, read: callable(string): (string|false)} $archive
     */
    private function readComicInfo(array $archive, string $fallbackTitle): BookMetadata
    {
        foreach ($archive['names'] as $name) {
            if (strcasecmp(basename($name), 'ComicInfo.xml') === 0) {
                $xml = ($archive['read'])($name);
                if ($xml !== false) {
                    return $this->parser->parse($xml, $fallbackTitle);
                }
            }
        }

        return BookMetadata::create(title: $fallbackTitle);
    }

    /**
     * @param array{names: list<string>, read: callable(string): (string|false)} $archive
     */
    private function readCover(array $archive): ?string
    {
        $images = array_filter(
            $archive['names'],
            fn (string $name): bool => in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true),
        );

        if ($images === []) {
            return null;
        }

        // Tri naturel : "page1.jpg" avant "page10.jpg" ; la première image est la couverture.
        natcasesort($images);
        $first = (string) reset($images);
        $bytes = ($archive['read'])($first);

        return $bytes === false ? null : $bytes;
    }
}
