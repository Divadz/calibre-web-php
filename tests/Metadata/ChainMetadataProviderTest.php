<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Metadata\ChainMetadataProvider;
use App\Metadata\ExternalMetadata;
use App\Metadata\MetadataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChainMetadataProviderTest extends TestCase
{
    #[Test]
    public function returnsResultsFromTheFirstProviderThatHasThem(): void
    {
        $chain = new ChainMetadataProvider(
            $this->provider('primaire', []),
            $this->provider('secondaire', [new ExternalMetadata('Trouvé chez le second')]),
        );

        $results = $chain->search('x');

        self::assertCount(1, $results);
        self::assertSame('Trouvé chez le second', $results[0]->title);
    }

    #[Test]
    public function doesNotConsultLaterProvidersWhenTheFirstSucceeds(): void
    {
        $second = $this->provider('secondaire', [new ExternalMetadata('jamais lu')]);
        $chain = new ChainMetadataProvider(
            $this->provider('primaire', [new ExternalMetadata('Google')]),
            $second,
        );

        $results = $chain->search('x');

        self::assertSame('Google', $results[0]->title);
        self::assertSame(0, $second->calls, 'le second fournisseur ne doit pas être interrogé');
    }

    #[Test]
    public function returnsEmptyWhenNoProviderHasResults(): void
    {
        $chain = new ChainMetadataProvider(
            $this->provider('a', []),
            $this->provider('b', []),
        );

        self::assertSame([], $chain->search('x'));
    }

    #[Test]
    public function nameJoinsAllProviderNames(): void
    {
        $chain = new ChainMetadataProvider(
            $this->provider('google-books', []),
            $this->provider('open-library', []),
        );

        self::assertSame('google-books + open-library', $chain->name());
    }

    /**
     * @param list<ExternalMetadata> $results
     */
    private function provider(string $name, array $results): MetadataProvider
    {
        return new class ($name, $results) implements MetadataProvider {
            public int $calls = 0;

            /** @param list<ExternalMetadata> $results */
            public function __construct(private string $providerName, private array $results)
            {
            }

            public function name(): string
            {
                return $this->providerName;
            }

            public function search(string $query, int $limit = 5): array
            {
                $this->calls++;

                return $this->results;
            }
        };
    }
}
