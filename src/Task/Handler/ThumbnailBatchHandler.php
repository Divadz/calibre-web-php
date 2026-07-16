<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Catalog\CalibreRepository;
use App\Catalog\CoverService;
use App\Task\Task;
use App\Task\TaskHandler;

/**
 * Pré-génère les vignettes de couverture (cahier des charges §8.1/§6.6) aux résolutions utilisées
 * par l'interface, pour que le premier affichage ne paie pas le coût GD. Réchauffe simplement le
 * cache de {@see CoverService} pour chaque livre pourvu d'une couverture.
 */
final class ThumbnailBatchHandler implements TaskHandler
{
    /** Résolutions utilisées par les templates : grille (200), édition (300), fiche (400). */
    private const DEFAULT_SIZES = [200, 300, 400];

    public function __construct(
        private readonly CalibreRepository $books,
        private readonly CoverService $covers,
    ) {
    }

    public function type(): string
    {
        return 'thumbnails';
    }

    public function handle(Task $task): string
    {
        /** @var list<int> $sizes */
        $sizes = [];
        foreach ((array) ($task->payload['sizes'] ?? self::DEFAULT_SIZES) as $size) {
            $sizes[] = (int) $size;
        }
        if ($sizes === []) {
            $sizes = self::DEFAULT_SIZES;
        }

        $count = 0;
        foreach ($this->books->listBookRefs(hasCover: true) as $ref) {
            foreach ($sizes as $size) {
                $this->covers->thumbnailPath($ref['id'], $ref['path'], true, $size);
            }
            $count++;
        }

        return "Vignettes générées pour {$count} livre(s) aux tailles " . implode('/', $sizes) . '.';
    }
}
