<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CoverService;
use App\Task\Task;
use App\Task\TaskHandler;
use App\Upload\MetadataExtractorRegistry;

/**
 * Régénère les couvertures manquantes (cahier des charges §8.1) : pour chaque livre sans couverture,
 * tente d'en extraire une depuis ses fichiers de format (via {@see MetadataExtractorRegistry}, la
 * même cascade que l'upload), l'écrit en cover.jpg et lève le drapeau has_cover. Borné par un limit
 * de payload pour rester dans la fenêtre du worker sur les grandes bibliothèques.
 */
final class CoverBackfillHandler implements TaskHandler
{
    public function __construct(
        private readonly CalibreRepository $books,
        private readonly MetadataExtractorRegistry $extractors,
        private readonly CoverService $covers,
        private readonly CalibreWriter $writer,
        private readonly string $libraryDirectory,
    ) {
    }

    public function type(): string
    {
        return 'cover-backfill';
    }

    public function handle(Task $task): string
    {
        $limit = max(1, (int) ($task->payload['limit'] ?? 200));

        $scanned = 0;
        $restored = 0;
        foreach ($this->books->listBookRefs(hasCover: false) as $ref) {
            if ($scanned >= $limit) {
                break;
            }
            $scanned++;

            $cover = $this->extractCover($ref['id'], $ref['path']);
            if ($cover !== null && $this->covers->storeOriginal($ref['path'], $cover)) {
                $this->writer->setHasCover($ref['id'], true);
                $restored++;
            }
        }

        return "Couvertures régénérées : {$restored} sur {$scanned} livre(s) sans couverture examiné(s).";
    }

    private function extractCover(int $bookId, string $bookPath): ?string
    {
        foreach ($this->books->formatsForBook($bookId) as $format) {
            $extension = strtolower($format->format);
            if (!$this->extractors->supports($extension)) {
                continue;
            }

            $path = rtrim($this->libraryDirectory, '/\\') . '/' . $bookPath . '/' . $format->filename();
            if (!is_file($path)) {
                continue;
            }

            $extracted = $this->extractors->extract($path, $extension, '');
            if ($extracted->coverData !== null) {
                return $extracted->coverData;
            }
        }

        return null;
    }
}
