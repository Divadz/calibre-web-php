<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Auth\UserRepository;
use App\Catalog\Book;
use App\Catalog\BookFormat;
use App\Catalog\CalibreRepository;
use App\Catalog\CalibreWriter;
use App\Catalog\CatalogFilter;
use App\Conversion\ConversionProviderRegistry;
use App\Mail\MailerService;
use App\Task\Task;
use App\Task\TaskHandler;
use RuntimeException;
use Throwable;

/**
 * Convertit un livre vers un format cible (KEPUB Kobo / AZW3 Kindle, cahier des charges §8.x) et
 * ajoute le résultat à la bibliothèque comme format Calibre supplémentaire. Exécuté en tâche de
 * fond : la conversion (binaire local ou API distante) est trop lente/coûteuse pour une requête web
 * synchrone, et le mutualisé plafonne les process et la mémoire.
 *
 * Payload : {book_id:int, to_format:string, provider?:string, deliver_to_kindle?:bool}. Si
 * deliver_to_kindle est vrai et que l'utilisateur à l'origine de la tâche a une adresse Kindle, le
 * format produit lui est envoyé par email dans la foulée (combinaison « meilleur format + livraison »).
 */
final class ConvertHandler implements TaskHandler
{
    public function __construct(
        private readonly CalibreRepository $books,
        private readonly CalibreWriter $writer,
        private readonly ConversionProviderRegistry $providers,
        private readonly string $libraryDirectory,
        private readonly ?MailerService $mailer = null,
        private readonly ?UserRepository $users = null,
    ) {
    }

    public function type(): string
    {
        return 'convert';
    }

    public function handle(Task $task): string
    {
        $bookId = (int) ($task->payload['book_id'] ?? 0);
        $toFormat = strtoupper((string) ($task->payload['to_format'] ?? ''));
        $preferred = is_string($task->payload['provider'] ?? null) ? (string) $task->payload['provider'] : null;

        if ($bookId <= 0 || $toFormat === '') {
            throw new RuntimeException('Paramètres de conversion invalides (book_id / to_format).');
        }

        // Tâche de maintenance : pas de filtrage par utilisateur (le contrôle d'accès a eu lieu à la mise en file).
        $book = $this->books->findById($bookId, CatalogFilter::none());
        if ($book === null) {
            throw new RuntimeException("Livre introuvable : {$bookId}");
        }

        if ($book->hasFormat($toFormat)) {
            return "Le format {$toFormat} existe déjà pour « {$book->title} », rien à faire.";
        }

        [$provider, $source] = $this->resolveProviderAndSource($book, $toFormat, $preferred);
        $sourcePath = $this->formatPath($book, $source);
        if (!is_file($sourcePath)) {
            throw new RuntimeException("Fichier source introuvable : {$sourcePath}");
        }

        $converted = $provider->convert($sourcePath, $source->format, $toFormat);
        try {
            $this->writer->addFormat($bookId, $converted, $toFormat);
        } finally {
            @unlink($converted);
        }

        $message = "Format {$toFormat} généré pour « {$book->title} » via {$provider->name()}.";

        if (($task->payload['deliver_to_kindle'] ?? false) === true) {
            $message .= ' ' . $this->deliverToKindle($task->userId, $bookId, $toFormat);
        }

        return $message;
    }

    /**
     * Choisit le format source (EPUB de préférence) et un moteur capable de le convertir vers la
     * cible. Lève si aucune combinaison n'est disponible.
     *
     * @return array{0: \App\Conversion\ConversionProvider, 1: BookFormat}
     */
    private function resolveProviderAndSource(Book $book, string $toFormat, ?string $preferred): array
    {
        $formats = $book->formats;
        usort($formats, static fn (BookFormat $a, BookFormat $b): int
            => (int) (strtoupper($b->format) === 'EPUB') <=> (int) (strtoupper($a->format) === 'EPUB'));

        foreach ($formats as $format) {
            $provider = $this->providers->forConversion($format->format, $toFormat, $preferred);
            if ($provider !== null) {
                return [$provider, $format];
            }
        }

        throw new RuntimeException("Aucun moteur ne peut convertir « {$book->title} » vers {$toFormat}.");
    }

    private function formatPath(Book $book, BookFormat $format): string
    {
        return rtrim($this->libraryDirectory, '/\\') . '/' . $book->path . '/' . $format->filename();
    }

    private function deliverToKindle(?int $userId, int $bookId, string $toFormat): string
    {
        if ($userId === null || $this->mailer === null || $this->users === null) {
            return 'Envoi Kindle ignoré (non configuré).';
        }
        if (!$this->mailer->isConfigured()) {
            return 'Envoi Kindle ignoré (serveur mail absent).';
        }

        $user = $this->users->findById($userId);
        if ($user === null || ($user->kindleEmail ?? '') === '') {
            return 'Envoi Kindle ignoré (adresse Kindle non renseignée).';
        }

        // On recharge le livre pour récupérer le format fraîchement ajouté et son chemin réel.
        $book = $this->books->findById($bookId, CatalogFilter::none());
        $format = $book?->format($toFormat);
        if ($book === null || $format === null) {
            return 'Envoi Kindle ignoré (format converti introuvable).';
        }

        $path = $this->formatPath($book, $format);
        if (!is_file($path)) {
            return 'Envoi Kindle ignoré (fichier converti introuvable).';
        }

        try {
            $this->mailer->sendAttachment(
                $user->kindleEmail,
                $book->title,
                'Envoyé depuis Calibre-Web PHP.',
                $path,
                $this->downloadName($book->title, $format),
            );

            return "Envoyé sur la liseuse Kindle ({$user->kindleEmail}).";
        } catch (Throwable) {
            return 'Échec de l\'envoi Kindle.';
        }
    }

    private function downloadName(string $title, BookFormat $format): string
    {
        $safe = preg_replace('/[\/\\\\:*?"<>|]/u', '_', $title) ?? $title;

        return trim($safe) . \App\Catalog\FormatExtensions::forFormat($format->format);
    }
}
