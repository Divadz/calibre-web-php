<?php

declare(strict_types=1);

namespace App\Conversion;

/**
 * Conversion EPUB → KEPUB via le binaire kepubify (auto-hébergé, cahier des charges §8.x).
 *
 * Contrainte serveur mutualisé prouvée en prod : la limite de 42 process (`ulimit -u`) fait échouer
 * kepubify (runtime Go) qui tente sinon de créer un thread OS par cœur (« failed to create new OS
 * thread », errno 11). On force donc `GOMAXPROCS=1`, ce qui suffit à le contenir. Le binaire pèse
 * ~3,5 Mo, sans commune mesure avec Calibre (~600 Mo, hors quota) : c'est le seul chemin de
 * conversion auto-hébergé viable ici.
 */
final class KepubifyProvider implements ConversionProvider
{
    public function __construct(
        private readonly string $binaryPath,
        private readonly string $temporaryDirectory,
    ) {
    }

    public function name(): string
    {
        return 'kepubify';
    }

    public function supports(string $fromFormat, string $toFormat): bool
    {
        return strtoupper($fromFormat) === 'EPUB' && strtoupper($toFormat) === 'KEPUB';
    }

    public function convert(string $sourcePath, string $fromFormat, string $toFormat): string
    {
        if (!$this->supports($fromFormat, $toFormat)) {
            throw new ConversionException("kepubify ne prend pas en charge {$fromFormat} → {$toFormat}.");
        }
        if (!is_file($this->binaryPath)) {
            throw new ConversionException("Binaire kepubify introuvable : {$this->binaryPath}");
        }
        if (!is_file($sourcePath)) {
            throw new ConversionException("Fichier source introuvable : {$sourcePath}");
        }

        $this->ensureDirectory($this->temporaryDirectory);
        $output = $this->temporaryDirectory . '/' . bin2hex(random_bytes(8)) . '.kepub.epub';

        $process = proc_open(
            [$this->binaryPath, '--output', $output, $sourcePath],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->temporaryDirectory,
            ['GOMAXPROCS' => '1', 'HOME' => $this->temporaryDirectory, 'PATH' => '/usr/bin:/bin'],
        );

        if (!is_resource($process)) {
            throw new ConversionException('Impossible de lancer le processus kepubify.');
        }

        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0 || !is_file($output)) {
            @unlink($output);
            $detail = trim($stderr !== '' ? $stderr : $stdout);

            throw new ConversionException("Échec de kepubify (code {$exitCode}) : {$detail}");
        }

        return $output;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new ConversionException("Impossible de créer le répertoire temporaire : {$directory}");
        }
    }
}
