<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * Couvertures et vignettes (cahier des charges §6.6) : GD pour le redimensionnement,
 * cache fichier par (livre, résolution). Le rendu de couverture PDF via convert/gs
 * relève de l'upload (Lot 4), pas de la consultation d'une bibliothèque déjà cataloguée.
 */
final class CoverService
{
    /**
     * Au-delà de ce nombre de pixels, on NE décode PAS l'image avec GD (le décodage charge
     * width*height*4 octets en mémoire → risque de fatal OOM, non catchable, donc 500). Les scans de
     * mangas peuvent être très grands ; dans ce cas on sert l'original tel quel (streamé, sans coût
     * mémoire) plutôt que de risquer un plantage. ~30 Mpx ≈ 4200×7000.
     */
    private const int MAX_DECODE_PIXELS = 30_000_000;

    public function __construct(
        private readonly string $libraryDirectory,
        private readonly string $cacheDirectory,
        private readonly string $placeholderPath,
    ) {
    }

    public function placeholderPath(): string
    {
        return $this->placeholderPath;
    }

    /**
     * Écrit une image (octets bruts d'un format quelconque) en cover.jpg dans le dossier du livre,
     * convertie en JPEG via GD (format lu par {@see originalPath()}). Utilisé par le backfill de
     * couvertures (§8.1). Retourne false si le dossier n'existe pas ou si l'image est illisible.
     */
    public function storeOriginal(string $bookPath, string $imageData): bool
    {
        $directory = rtrim($this->libraryDirectory, '/\\') . '/' . $bookPath;
        if (!is_dir($directory)) {
            return false;
        }

        $image = @imagecreatefromstring($imageData);
        if ($image === false) {
            return false;
        }

        $ok = imagejpeg($image, $directory . '/cover.jpg', 85);
        imagedestroy($image);

        return $ok;
    }

    public function originalPath(string $bookPath, bool $hasCover): ?string
    {
        if (!$hasCover) {
            return null;
        }

        $path = rtrim($this->libraryDirectory, '/\\') . '/' . $bookPath . '/cover.jpg';

        return is_file($path) ? $path : null;
    }

    /** Chemin d'une vignette JPEG mise en cache, générée à la demande ; jamais null (repli sur le placeholder). */
    public function thumbnailPath(int $bookId, string $bookPath, bool $hasCover, int $maxDimension): string
    {
        $original = $this->originalPath($bookPath, $hasCover);
        if ($original === null) {
            return $this->placeholderPath;
        }

        if (!is_dir($this->cacheDirectory)) {
            mkdir($this->cacheDirectory, 0775, true);
        }

        $cachePath = "{$this->cacheDirectory}/{$bookId}-{$maxDimension}.jpg";

        if (is_file($cachePath) && filemtime($cachePath) >= filemtime($original)) {
            return $cachePath;
        }

        return $this->generateThumbnail($original, $cachePath, $maxDimension) ? $cachePath : $original;
    }

    private function generateThumbnail(string $source, string $destination, int $maxDimension): bool
    {
        // Garde-fou : on inspecte les dimensions SANS décoder (getimagesize lit juste l'en-tête).
        // Image trop grande ou non-JPEG → on renonce au redimensionnement GD (l'appelant sert
        // alors l'original), ce qui évite un fatal OOM sur les scans volumineux.
        $info = @getimagesize($source);
        if ($info === false) {
            return false;
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || ($width * $height) > self::MAX_DECODE_PIXELS) {
            return false;
        }
        if (($info[2] ?? 0) !== IMAGETYPE_JPEG) {
            return false;
        }

        // Marge mémoire pour le décodage d'une couverture (une seule fois par livre, puis mise en cache).
        $previousLimit = ini_set('memory_limit', '256M');

        $image = @imagecreatefromjpeg($source);
        if ($image === false) {
            if ($previousLimit !== false) {
                ini_set('memory_limit', $previousLimit);
            }

            return false;
        }

        $scale = min(1.0, $maxDimension / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        $ok = imagejpeg($resized, $destination, 85);

        imagedestroy($image);
        imagedestroy($resized);

        if ($previousLimit !== false) {
            ini_set('memory_limit', $previousLimit);
        }

        return $ok;
    }
}
