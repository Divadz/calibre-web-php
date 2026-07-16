<?php

declare(strict_types=1);

namespace App\Tests\Upload;

use App\Upload\BookMetadataForm;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BookMetadataFormTest extends TestCase
{
    #[Test]
    public function parsesAllStandardFieldsFromPost(): void
    {
        $meta = BookMetadataForm::fromPost([
            'title' => 'The Hobbit',
            'authors' => 'John Tolkien & Christopher Tolkien',
            'series' => 'Middle-earth',
            'series_index' => '1.5',
            'publisher' => 'Allen & Unwin',
            'tags' => 'Fantasy, Classic',
            'languages' => 'en, fr',
            'rating' => '4',
            'comment' => 'There and back again.',
            'identifiers' => "isbn:9780261103344\ngoogle:abc123",
            'pubdate' => '1937-09-21',
        ]);

        self::assertSame('The Hobbit', $meta->title);
        self::assertSame(['John Tolkien', 'Christopher Tolkien'], $meta->authors);
        self::assertSame('Middle-earth', $meta->series);
        self::assertSame(1.5, $meta->seriesIndex);
        self::assertSame('Allen & Unwin', $meta->publisher);
        self::assertSame(['Fantasy', 'Classic'], $meta->tags);
        self::assertSame(['eng', 'fra'], $meta->languages);
        self::assertSame(8, $meta->rating); // 4 étoiles → 8 demi-étoiles
        self::assertSame('There and back again.', $meta->comment);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame('9780261103344', $meta->identifiers[0]->value);
        self::assertSame('google', $meta->identifiers[1]->type);
        self::assertSame('1937-09-21', $meta->pubdate?->format('Y-m-d'));
    }

    #[Test]
    public function emptyOptionalFieldsBecomeNullOrDefaults(): void
    {
        $meta = BookMetadataForm::fromPost(['title' => 'Solo']);

        self::assertSame('Solo', $meta->title);
        self::assertSame(['Unknown'], $meta->authors); // aucun auteur → Unknown
        self::assertNull($meta->series);
        self::assertSame(1.0, $meta->seriesIndex);
        self::assertNull($meta->publisher);
        self::assertSame([], $meta->tags);
        self::assertNull($meta->rating);
        self::assertNull($meta->comment);
        self::assertSame([], $meta->identifiers);
        self::assertNull($meta->pubdate);
    }

    #[Test]
    public function ratingIsClampedToFiveStars(): void
    {
        self::assertSame(10, BookMetadataForm::fromPost(['title' => 'X', 'rating' => '9'])->rating);
        self::assertSame(0, BookMetadataForm::fromPost(['title' => 'X', 'rating' => '0'])->rating);
    }

    #[Test]
    public function invalidIdentifierLinesAreIgnored(): void
    {
        $meta = BookMetadataForm::fromPost([
            'title' => 'X',
            'identifiers' => "isbn:123\nligne sans deux-points\n:valeur-sans-type\namazon:B00X",
        ]);

        self::assertCount(2, $meta->identifiers);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame('amazon', $meta->identifiers[1]->type);
    }
}
