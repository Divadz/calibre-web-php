<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Metadata\AggregateMetadataProvider;
use App\Metadata\ExternalMetadata;
use App\Metadata\MetadataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AggregateMetadataProviderTest extends TestCase
{
    #[Test]
    public function concatenatesResultsFromAllProvidersAndStampsSource(): void
    {
        $aggregate = new AggregateMetadataProvider(
            $this->provider('mangadex', [new ExternalMetadata('One Piece')]),
            $this->provider('bnf', [new ExternalMetadata('Le Hobbit')]),
        );

        $results = $aggregate->search('x');

        self::assertCount(2, $results);
        self::assertSame('One Piece', $results[0]->title);
        self::assertSame('mangadex', $results[0]->source);
        self::assertSame('Le Hobbit', $results[1]->title);
        self::assertSame('bnf', $results[1]->source);
    }

    #[Test]
    public function queriesEveryProviderEvenWhenOneIsEmpty(): void
    {
        $second = $this->provider('bnf', [new ExternalMetadata('Trouvé')]);
        $aggregate = new AggregateMetadataProvider(
            $this->provider('mangadex', []),
            $second,
        );

        $results = $aggregate->search('x');

        self::assertCount(1, $results);
        self::assertSame('Trouvé', $results[0]->title);
        self::assertSame(1, $second->calls);
    }

    #[Test]
    public function distributesTheLimitAcrossProvidersWithAMinimumPerSource(): void
    {
        $p = $this->provider('a', []);
        $aggregate = new AggregateMetadataProvider($p, $this->provider('b', []));

        $aggregate->search('x', 6);

        // 6 / 2 = 3 candidats par source (plancher de 3 respecté).
        self::assertSame(3, $p->lastLimit);
    }

    #[Test]
    public function returnsEmptyWithoutProviders(): void
    {
        self::assertSame([], (new AggregateMetadataProvider())->search('x'));
    }

    /**
     * @param list<ExternalMetadata> $results
     */
    private function provider(string $name, array $results): MetadataProvider
    {
        return new class ($name, $results) implements MetadataProvider {
            public int $calls = 0;
            public int $lastLimit = 0;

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
                $this->lastLimit = $limit;

                return $this->results;
            }
        };
    }
}
