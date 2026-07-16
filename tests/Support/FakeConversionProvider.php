<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Conversion\ConversionException;
use App\Conversion\ConversionProvider;

/** Moteur de conversion factice : produit un fichier au contenu fixé, pour tester registre et handler. */
final class FakeConversionProvider implements ConversionProvider
{
    /** @var list<array{0: string, 1: string}> */
    public array $calls = [];

    /**
     * @param list<array{0: string, 1: string}> $supported Couples [from, to] pris en charge (majuscules).
     */
    public function __construct(
        private readonly string $name,
        private readonly array $supported,
        private readonly string $outputContent = 'converted',
        private readonly string $outputExtension = '.out',
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function supports(string $fromFormat, string $toFormat): bool
    {
        foreach ($this->supported as [$from, $to]) {
            if (strtoupper($fromFormat) === $from && strtoupper($toFormat) === $to) {
                return true;
            }
        }

        return false;
    }

    public function convert(string $sourcePath, string $fromFormat, string $toFormat): string
    {
        $this->calls[] = [$fromFormat, $toFormat];

        if (!$this->supports($fromFormat, $toFormat)) {
            throw new ConversionException("FakeConversionProvider : {$fromFormat} → {$toFormat} non pris en charge.");
        }

        $output = sys_get_temp_dir() . '/cwphp-fakeconv-' . bin2hex(random_bytes(6)) . $this->outputExtension;
        file_put_contents($output, $this->outputContent);

        return $output;
    }
}
