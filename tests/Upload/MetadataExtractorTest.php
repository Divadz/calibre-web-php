<?php

declare(strict_types=1);

namespace App\Tests\Upload;

use App\Upload\ComicInfoParser;
use App\Upload\ComicMetadataExtractor;
use App\Upload\EpubMetadataExtractor;
use App\Upload\Fb2MetadataParser;
use App\Upload\LanguageCodes;
use App\Upload\OpfMetadataParser;
use PharData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class MetadataExtractorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/cwphp-extract-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    #[Test]
    public function languageCodesNormaliseToIso6392(): void
    {
        self::assertSame('fra', LanguageCodes::toIso6392('fr'));
        self::assertSame('eng', LanguageCodes::toIso6392('en-US'));
        self::assertSame('jpn', LanguageCodes::toIso6392('JA'));
        self::assertSame('xyz', LanguageCodes::toIso6392('xyz')); // inconnu → tel quel
    }

    #[Test]
    public function opfParserExtractsDublinCoreAndCalibreSeries(): void
    {
        $opf = <<<'XML'
        <?xml version="1.0"?>
        <package xmlns="http://www.idpf.org/2007/opf" version="2.0">
          <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
            <dc:title>The Hobbit</dc:title>
            <dc:creator opf:role="aut">John Ronald Reuel Tolkien</dc:creator>
            <dc:creator opf:role="ill">Some Illustrator</dc:creator>
            <dc:publisher>Allen &amp; Unwin</dc:publisher>
            <dc:language>en</dc:language>
            <dc:subject>Fantasy</dc:subject>
            <dc:subject>Classic</dc:subject>
            <dc:description>There and back again.</dc:description>
            <dc:identifier opf:scheme="ISBN">9780261103344</dc:identifier>
            <dc:date>2020-05-01</dc:date>
            <meta name="calibre:series" content="Middle-earth"/>
            <meta name="calibre:series_index" content="1"/>
            <meta name="cover" content="cover-img"/>
          </metadata>
          <manifest>
            <item id="cover-img" href="images/cover.jpg" media-type="image/jpeg"/>
          </manifest>
        </package>
        XML;

        $result = (new OpfMetadataParser())->parse($opf, 'fallback');
        $meta = $result->metadata;

        self::assertSame('The Hobbit', $meta->title);
        self::assertSame(['John Ronald Reuel Tolkien'], $meta->authors); // illustrateur ignoré
        self::assertSame('Middle-earth', $meta->series);
        self::assertSame(1.0, $meta->seriesIndex);
        self::assertSame('Allen & Unwin', $meta->publisher);
        self::assertSame(['Fantasy', 'Classic'], $meta->tags);
        self::assertSame(['eng'], $meta->languages);
        self::assertSame('There and back again.', $meta->comment);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame('9780261103344', $meta->identifiers[0]->value);
        self::assertSame('images/cover.jpg', $result->coverHref);
    }

    #[Test]
    public function opfParserFallsBackToProvidedTitleWhenMissing(): void
    {
        $result = (new OpfMetadataParser())->parse('<package><metadata/></package>', 'Fallback Title');
        self::assertSame('Fallback Title', $result->metadata->title);
    }

    #[Test]
    public function epubExtractorReadsMetadataAndCoverFromArchive(): void
    {
        $path = $this->buildEpub();
        $extracted = (new EpubMetadataExtractor())->extract($path, 'ignored');

        self::assertSame('The Hobbit', $extracted->metadata->title);
        self::assertSame(['John Tolkien'], $extracted->metadata->authors);
        self::assertNotNull($extracted->coverData);
        self::assertSame('COVERBYTES', $extracted->coverData);
    }

    #[Test]
    public function epubExtractorFallsBackToSpineFirstPageImageWhenNoExplicitCover(): void
    {
        // Reproduit un vieil EPUB Calibre : aucune meta cover, la couverture est l'image
        // référencée dans le premier document du spine (page de couverture).
        $path = $this->tmpDir . '/nocover.epub';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('META-INF/container.xml', <<<'XML'
            <?xml version="1.0"?>
            <container xmlns="urn:oasis:names:tc:opendocument:xmlns:container" version="1.0">
              <rootfiles><rootfile full-path="content.opf" media-type="application/oebps-package+xml"/></rootfiles>
            </container>
            XML);
        $zip->addFromString('content.opf', <<<'XML'
            <?xml version="1.0"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Le Contrat</dc:title></metadata>
              <manifest>
                <item href="index-148_1.jpg" id="id6" media-type="image/jpeg"/>
                <item href="index-1_1.jpg" id="id2" media-type="image/jpeg"/>
                <item href="PL0.xhtml" id="ixPL0" media-type="application/xhtml+xml"/>
              </manifest>
              <spine><itemref idref="ixPL0"/></spine>
            </package>
            XML);
        $zip->addFromString('PL0.xhtml', '<html><body><img src="index-1_1.jpg"/></body></html>');
        $zip->addFromString('index-1_1.jpg', 'REALCOVER');
        $zip->addFromString('index-148_1.jpg', 'LATEPAGE');
        $zip->close();

        $extracted = (new EpubMetadataExtractor())->extract($path, 'ignored');

        self::assertSame('Le Contrat', $extracted->metadata->title);
        self::assertSame('REALCOVER', $extracted->coverData); // image de la page de couverture, pas la 1re du manifeste
    }

    #[Test]
    public function fb2ParserExtractsMetadataAndBase64Cover(): void
    {
        $coverBytes = 'FB2COVER';
        $base64 = base64_encode($coverBytes);
        $fb2 = <<<XML
        <?xml version="1.0" encoding="utf-8"?>
        <FictionBook xmlns="http://www.gribuser.ru/xml/fictionbook/2.0" xmlns:l="http://www.w3.org/1999/xlink">
          <description>
            <title-info>
              <genre>sf</genre>
              <author><first-name>Ivan</first-name><last-name>Petrov</last-name></author>
              <book-title>Zvezda</book-title>
              <annotation><p>Une histoire.</p></annotation>
              <lang>ru</lang>
              <sequence name="Galaxie" number="3"/>
              <coverpage><image l:href="#cover.jpg"/></coverpage>
            </title-info>
            <publish-info><publisher>Kosmos</publisher><isbn>12345</isbn></publish-info>
          </description>
          <binary id="cover.jpg" content-type="image/jpeg">{$base64}</binary>
        </FictionBook>
        XML;

        $extracted = (new Fb2MetadataParser())->parse($fb2, 'fallback');
        $meta = $extracted->metadata;

        self::assertSame('Zvezda', $meta->title);
        self::assertSame(['Ivan Petrov'], $meta->authors);
        self::assertSame('Galaxie', $meta->series);
        self::assertSame(3.0, $meta->seriesIndex);
        self::assertSame('Kosmos', $meta->publisher);
        self::assertSame(['sf'], $meta->tags);
        self::assertSame(['rus'], $meta->languages);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame($coverBytes, $extracted->coverData);
    }

    #[Test]
    public function comicInfoParserSplitsWritersAndGenres(): void
    {
        $xml = <<<'XML'
        <?xml version="1.0"?>
        <ComicInfo>
          <Title>Issue One</Title>
          <Series>Saga</Series>
          <Number>2</Number>
          <Writer>Brian K. Vaughan, Fiona Staples</Writer>
          <Publisher>Image</Publisher>
          <Genre>Science Fiction, Fantasy</Genre>
          <LanguageISO>en</LanguageISO>
          <Summary>Résumé.</Summary>
        </ComicInfo>
        XML;

        $meta = (new ComicInfoParser())->parse($xml, 'fallback');

        self::assertSame('Issue One', $meta->title);
        self::assertSame(['Brian K. Vaughan', 'Fiona Staples'], $meta->authors);
        self::assertSame('Saga', $meta->series);
        self::assertSame(2.0, $meta->seriesIndex);
        self::assertSame('Image', $meta->publisher);
        self::assertSame(['Science Fiction', 'Fantasy'], $meta->tags);
        self::assertSame(['eng'], $meta->languages);
    }

    #[Test]
    public function cbzExtractorReadsComicInfoAndFirstImageAsCover(): void
    {
        $path = $this->tmpDir . '/comic.cbz';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('ComicInfo.xml', '<ComicInfo><Series>Saga</Series><Number>1</Number></ComicInfo>');
        $zip->addFromString('page10.jpg', 'PAGE10');
        $zip->addFromString('page1.jpg', 'PAGE1'); // doit être choisie (tri naturel)
        $zip->close();

        $extracted = (new ComicMetadataExtractor())->extract($path, 'fallback');

        self::assertSame('Saga', $extracted->metadata->title);
        self::assertSame('Saga', $extracted->metadata->series);
        self::assertSame('PAGE1', $extracted->coverData);
    }

    #[Test]
    public function cbtExtractorReadsTarArchive(): void
    {
        $path = $this->tmpDir . '/comic.cbt';
        $tar = new PharData($path);
        $tar->addFromString('ComicInfo.xml', '<ComicInfo><Title>Tar Comic</Title></ComicInfo>');
        $tar->addFromString('001.jpg', 'TARPAGE1');

        $extracted = (new ComicMetadataExtractor())->extract($path, 'fallback');

        self::assertSame('Tar Comic', $extracted->metadata->title);
        self::assertSame('TARPAGE1', $extracted->coverData);
    }

    private function buildEpub(): string
    {
        $path = $this->tmpDir . '/book.epub';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('META-INF/container.xml', <<<'XML'
            <?xml version="1.0"?>
            <container xmlns="urn:oasis:names:tc:opendocument:xmlns:container" version="1.0">
              <rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles>
            </container>
            XML);
        $zip->addFromString('OEBPS/content.opf', <<<'XML'
            <?xml version="1.0"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
                <dc:title>The Hobbit</dc:title>
                <dc:creator opf:role="aut">John Tolkien</dc:creator>
                <meta name="cover" content="cover-img"/>
              </metadata>
              <manifest><item id="cover-img" href="images/cover.jpg" media-type="image/jpeg"/></manifest>
            </package>
            XML);
        $zip->addFromString('OEBPS/images/cover.jpg', 'COVERBYTES');
        $zip->close();

        return $path;
    }
}
