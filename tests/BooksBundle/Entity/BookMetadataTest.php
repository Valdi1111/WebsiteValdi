<?php

namespace App\Tests\BooksBundle\Entity;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The fields of BookMetadata that need care on their way in and out:
 * - setModified() keeps the instant and stores it as the UTC wall-clock time;
 * - setCoverEntry() sets the entry, its version and the "has cover" flag together;
 * - through the real serializer of the application (group "book:metadata") the publication is a plain "Y-m-d" day
 *   that no time zone can move, and the internal cover entry and version are not exposed.
 */
class BookMetadataTest extends KernelTestCase
{
    public function testModifiedIsStoredInUtc(): void
    {
        $metadata = (new BookMetadata())->setModified(new \DateTimeImmutable('2020-10-04T07:40:25+09:00'));

        $modified = $metadata->getModified();
        $this->assertNotNull($modified);
        $this->assertSame('2020-10-03 22:40:25', $modified->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $modified->getTimezone()->getName());
        $this->assertSame((new \DateTimeImmutable('2020-10-04T07:40:25+09:00'))->getTimestamp(), $modified->getTimestamp(), 'The same instant');

        $this->assertNull($metadata->setModified(null)->getModified());
    }

    public function testCoverEntryAndFlagGoTogether(): void
    {
        $metadata = new BookMetadata();
        $this->assertFalse($metadata->hasCover());
        $this->assertNull($metadata->getCoverPath());
        $this->assertNull($metadata->getCoverVersion());

        $metadata->setCoverEntry('OEBPS/Images/cover.jpg', '0a1b2c3d');
        $this->assertTrue($metadata->hasCover());
        $this->assertSame('OEBPS/Images/cover.jpg', $metadata->getCoverPath());
        $this->assertSame('0a1b2c3d', $metadata->getCoverVersion());

        $metadata->setCoverEntry(null, '0a1b2c3d');
        $this->assertFalse($metadata->hasCover());
        $this->assertNull($metadata->getCoverPath());
        $this->assertNull($metadata->getCoverVersion(), 'No entry, no version');
    }

    public function testBookIdComesFromTheBook(): void
    {
        $book = new Book();
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);
        $metadata = new BookMetadata();
        $this->assertNull($metadata->getBookId());

        $book->setBookMetadata($metadata);

        $this->assertSame($book, $metadata->getBook());
        $this->assertSame(7, $metadata->getBookId());
    }

    public function testThePublicationIsSerializedAsADay(): void
    {
        $metadata = (new BookMetadata())
            ->setIdentifier('urn:uuid:1234')
            ->setTitle('The Main Title')
            ->setCreator('Aki Author')
            ->setCreators([['name' => 'Aki Author', 'role' => 'aut', 'file_as' => 'Author, Aki', 'kind' => 'creator']])
            ->setPublisher('Fixture Press')
            ->setLanguage('en')
            ->setRights('All rights reserved')
            ->setPublication(EpubMetadataExtractor::parseDay('2021-04-20T00:00:00+09:00'))
            ->setModified(EpubMetadataExtractor::parseInstant('2020-10-04T07:40:25+09:00'))
            ->setSeries('The Fixture Saga')
            ->setSeriesIndex('7.50')
            ->setCoverEntry('OEBPS/Images/cover.jpg', '0a1b2c3d');

        $data = self::getContainer()->get(NormalizerInterface::class)->normalize($metadata, 'json', ['groups' => ['book:metadata']]);

        $this->assertSame('2021-04-20', $data['publication'], 'A day, without time or zone');
        $this->assertSame((new \DateTimeImmutable('2020-10-03T22:40:25Z'))->getTimestamp(), (new \DateTimeImmutable($data['modified']))->getTimestamp(), 'The instant survives');
        $this->assertStringContainsString('2020-10-03T22:40:25', $data['modified'], 'Sent in UTC');
        $this->assertSame('urn:uuid:1234', $data['identifier']);
        $this->assertSame('The Main Title', $data['title']);
        $this->assertSame('Aki Author', $data['creator']);
        $this->assertSame([['name' => 'Aki Author', 'role' => 'aut', 'file_as' => 'Author, Aki', 'kind' => 'creator']], $data['creators']);
        $this->assertSame('Fixture Press', $data['publisher']);
        $this->assertSame('en', $data['language']);
        $this->assertSame('All rights reserved', $data['rights']);
        $this->assertSame('The Fixture Saga', $data['series']);
        $this->assertSame('7.50', $data['series_index']);
        $this->assertTrue($data['cover']);
        foreach (['book', 'cover_path', 'coverPath', 'cover_version', 'coverVersion', 'cover_entry', 'coverEntry'] as $internal) {
            $this->assertArrayNotHasKey($internal, $data);
        }
    }

    public function testThePublicationDayDoesNotMoveWithTheTimezone(): void
    {
        $normalizer = self::getContainer()->get(NormalizerInterface::class);
        $previous = date_default_timezone_get();
        try {
            foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'UTC'] as $timezone) {
                date_default_timezone_set($timezone);
                $metadata = (new BookMetadata())->setPublication(EpubMetadataExtractor::parseDay('2019-02-21'));

                $data = $normalizer->normalize($metadata, 'json', ['groups' => ['book:metadata']]);

                $this->assertSame('2019-02-21', $data['publication'], $timezone);
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testEmptyMetadataSerializeAsNulls(): void
    {
        $data = self::getContainer()->get(NormalizerInterface::class)->normalize(new BookMetadata(), 'json', ['groups' => ['book:metadata']]);

        $this->assertNull($data['publication']);
        $this->assertNull($data['modified']);
        $this->assertNull($data['series_index']);
        $this->assertFalse($data['cover']);
    }

    public function testTheListGroupKeepsOnlyWhatTheLibraryShows(): void
    {
        $metadata = (new BookMetadata())->setTitle('The Main Title')->setCreator('Aki Author')->setPublisher('Fixture Press')->setPublication(new \DateTimeImmutable('2019-02-21'));

        $data = self::getContainer()->get(NormalizerInterface::class)->normalize($metadata, 'json', ['groups' => ['book:list']]);

        $this->assertSame(['The Main Title', 'Aki Author', false], [$data['title'], $data['creator'], $data['cover']]);
        $this->assertArrayNotHasKey('publisher', $data);
        $this->assertArrayNotHasKey('publication', $data);
    }
}
