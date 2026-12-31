<?php

namespace App\Tests\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Shelf;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\Tests\BooksBundle\ShelfMetadataTestTrait;
use App\Tests\CoreBundle\TestImages;
use PHPUnit\Framework\TestCase;

/**
 * The covers that an admin chooses or sends for a shelf, and the way back to the one of its first book.
 */
class CoverManagerTest extends TestCase
{
    use ShelfMetadataTestTrait;

    public function testTheCoversOfASeries(): void
    {
        $this->matchedShelf();
        $this->answers['/v1/series/84752/images'] = self::fixture('images-3397.json');

        $covers = $this->coverManager()->all($this->shelves[5]);

        $this->assertSame('/v1/series/84752/images?type=volume&language=en&language=ja&limit=50&page=1', array_last($this->asked), 'Also the ones of the first edition');
        $this->assertSame([0, 'Cover of the series'], [$covers[0]['id'], $covers[0]['label']]);
        $this->assertStringStartsWith('https://cdn.mangabaka.org/plain/w240/', $covers[0]['url']);
        $this->assertContains('Volume 1', array_column($covers, 'label'));
    }

    public function testAShelfWithoutAMatchHasNone(): void
    {
        $this->assertSame([], $this->coverManager()->all($this->addShelf(5, 'Folder')));
        $this->assertSame([], $this->asked);
    }

    public function testAChosenCoverThenAnUploadedOneThenTheOneOfTheFirstBook(): void
    {
        $shelf = $this->matchedShelf();
        $metadata = $this->metadata[5];
        $this->answers['/v1/series/84752/images'] = self::fixture('images-3397.json');
        $this->answers['https://cdn'] = self::image();
        $this->assertSame(CoverSource::Page, $metadata->getCoverSource(), 'The one of MangaBaka is never taken by itself');

        $this->coverManager()->choose($shelf, 0);

        $chosen = $metadata->getCoverPath();
        $this->assertStringStartsWith('shelves/5/', (string) $chosen);
        $this->assertSame([CoverSource::Provider, ['cover'], [$chosen]], [$metadata->getCoverSource(), $metadata->getLockedFields(), $this->storedCovers()]);
        $this->assertSame(["books_thumb/$chosen", "books_cover/$chosen"], $this->warmed);

        $this->coverManager()->upload($shelf, TestImages::content('mine', 72, 97));

        $uploaded = $metadata->getCoverPath();
        $this->assertSame([CoverSource::Upload, [$uploaded]], [$metadata->getCoverSource(), $this->storedCovers()]);
        $this->assertContains($chosen, $this->forgotten);

        $this->coverManager()->reset($shelf);

        $this->assertSame([CoverSource::Page, null, [], []], [$metadata->getCoverSource(), $metadata->getCoverPath(), $metadata->getLockedFields(), $this->storedCovers()]);
        $this->assertSame([], array_filter($this->forgotten, static fn (string $path): bool => !str_starts_with($path, 'shelves/5')), 'Not the images of a book');
    }

    public function testAnUploadForAShelfWithoutMetadata(): void
    {
        $this->coverManager()->upload($this->addShelf(5, 'Folder'), TestImages::content('mine', 72, 97));

        $this->assertSame([$this->metadata[5]->getCoverPath()], $this->storedCovers());
    }

    public function testAShelfThatIsDeletedDuringTheDownload(): void
    {
        $shelf = $this->matchedShelf();
        $this->answers['/v1/series/84752/images'] = self::fixture('images-3397.json');
        $this->answers['https://cdn'] = self::image();
        $this->meanwhile['https://cdn'] = function (): void {
            unset($this->shelves[5]);
        };

        try {
            $this->coverManager()->choose($shelf, 0);
            $this->fail('It must be refused.');
        } catch (MetadataException $e) {
            $this->assertSame([404, []], [$e->getStatusCode(), $this->storedCovers()]);
        }
    }

    private function matchedShelf(): Shelf
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);

        return $shelf;
    }
}
