<?php

declare(strict_types=1);

namespace App\Tests\Database;

use App\Database\CalibreFunctions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CalibreFunctionsTest extends TestCase
{
    #[Test]
    public function titleSortMovesLeadingArticleToTheEnd(): void
    {
        self::assertSame('Hobbit, The', CalibreFunctions::titleSort('The Hobbit'));
        self::assertSame('Great Gatsby, A', CalibreFunctions::titleSort('A Great Gatsby'));
        self::assertSame('Inspector Calls, An', CalibreFunctions::titleSort('An Inspector Calls'));
    }

    #[Test]
    public function titleSortIsCaseInsensitiveOnTheArticle(): void
    {
        self::assertSame('Hobbit, the', CalibreFunctions::titleSort('the Hobbit'));
    }

    #[Test]
    public function titleSortLeavesTitlesWithoutLeadingArticleUnchanged(): void
    {
        self::assertSame('Dune', CalibreFunctions::titleSort('Dune'));
        self::assertSame('Theory of Everything', CalibreFunctions::titleSort('Theory of Everything'));
        self::assertSame('Antigone', CalibreFunctions::titleSort('Antigone'));
    }

    #[Test]
    public function titleSortTrimsSurroundingWhitespace(): void
    {
        self::assertSame('Hobbit, The', CalibreFunctions::titleSort('  The Hobbit  '));
    }

    #[Test]
    public function authorSortInvertsFirstAndLastName(): void
    {
        self::assertSame('Herbert, Frank', CalibreFunctions::authorSort('Frank Herbert'));
        // MVP : simple inversion du dernier token — les particules composées ("Le Guin",
        // "von Neumann") ne sont pas gérées finement (Calibre les recalcule de son côté).
        self::assertSame('Tolkien, John Ronald Reuel', CalibreFunctions::authorSort('John Ronald Reuel Tolkien'));
    }

    #[Test]
    public function authorSortLeavesSingleTokenNamesUnchanged(): void
    {
        self::assertSame('Voltaire', CalibreFunctions::authorSort('Voltaire'));
        self::assertSame('Unknown', CalibreFunctions::authorSort('Unknown'));
    }

    #[Test]
    public function uuid4HasCanonicalVersion4Format(): void
    {
        $uuid = CalibreFunctions::uuid4();

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid,
        );
    }

    #[Test]
    public function uuid4IsRandomEachCall(): void
    {
        self::assertNotSame(CalibreFunctions::uuid4(), CalibreFunctions::uuid4());
    }
}
