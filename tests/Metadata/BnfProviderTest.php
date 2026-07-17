<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Metadata\BnfProvider;
use App\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BnfProviderTest extends TestCase
{
    private const string SRU_XML = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <srw:searchRetrieveResponse xmlns:srw="http://www.loc.gov/zing/srw/">
          <srw:numberOfRecords>1</srw:numberOfRecords>
          <srw:records>
            <srw:record>
              <srw:recordData>
                <oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/"
                           xmlns:dc="http://purl.org/dc/elements/1.1/">
                  <dc:title>Le Hobbit</dc:title>
                  <dc:creator>Tolkien, John Ronald Reuel</dc:creator>
                  <dc:publisher>Christian Bourgois</dc:publisher>
                  <dc:date>impr. 2012</dc:date>
                  <dc:description>Un roman de fantasy.</dc:description>
                  <dc:subject>Fantasy</dc:subject>
                  <dc:subject>Aventure</dc:subject>
                  <dc:identifier>ISBN 978-2-267-02330-5 (br.)</dc:identifier>
                  <dc:language>fre</dc:language>
                </oai_dc:dc>
              </srw:recordData>
            </srw:record>
          </srw:records>
        </srw:searchRetrieveResponse>
        XML;

    #[Test]
    public function parsesDublinCoreRecords(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, self::SRU_XML);

        $results = (new BnfProvider($http, 'https://bnf.test/SRU'))->search('hobbit tolkien');

        self::assertCount(1, $results);
        $meta = $results[0];
        self::assertSame('Le Hobbit', $meta->title);
        self::assertSame(['Tolkien, John Ronald Reuel'], $meta->authors);
        self::assertSame('Christian Bourgois', $meta->publisher);
        self::assertSame('2012', $meta->publishedDate); // année extraite de « impr. 2012 »
        self::assertSame('Un roman de fantasy.', $meta->description);
        self::assertSame(['Fantasy', 'Aventure'], $meta->categories);
        self::assertSame('isbn', $meta->identifiers[0]->type);
        self::assertSame('9782267023305', $meta->identifiers[0]->value); // tirets retirés
    }

    #[Test]
    public function buildsSruQueryUrl(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, self::SRU_XML);

        (new BnfProvider($http, 'https://bnf.test/SRU'))->search('foo bar', 4);

        $url = $http->sends[0]['url'];
        self::assertStringContainsString('operation=searchRetrieve', $url);
        self::assertStringContainsString('recordSchema=dublincore', $url);
        self::assertStringContainsString('maximumRecords=4', $url);
        self::assertStringContainsString('bib.anywhere', rawurldecode($url));
    }

    #[Test]
    public function returnsEmptyOnBlankQueryWithoutCallingHttp(): void
    {
        $http = new FakeHttpClient();

        self::assertSame([], (new BnfProvider($http))->search('   '));
        self::assertSame([], $http->sends);
    }

    #[Test]
    public function returnsEmptyOnMalformedXml(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(200, '<not-xml <<<');

        self::assertSame([], (new BnfProvider($http, 'https://bnf.test/SRU'))->search('x'));
    }

    #[Test]
    public function returnsEmptyOnHttpError(): void
    {
        $http = new FakeHttpClient();
        $http->queueSend(500, 'boom');

        self::assertSame([], (new BnfProvider($http, 'https://bnf.test/SRU'))->search('x'));
    }
}
