<?php

namespace App\Tests\BooksBundle\Service\Metadata;

use App\CoreBundle\Exception\MetadataException;
use App\Tests\BooksBundle\ShelfMetadataTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A shelf is matched with a series of MangaBaka only when it is certain: by the entry of AniList that RanobeDB gives, else
 * by its exact name among the novels.
 */
class ShelfMatcherTest extends TestCase
{
    use ShelfMetadataTestTrait;

    public function testByTheEntryOfAnilistOfItsSeriesOnRanobeDb(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf');

        $this->assertSame(84752, $this->find());
        $this->assertSame(['/v1/source/anilist/39115'], $this->asked, 'MangaBaka is not searched');
        $this->assertSame([677, [677, 6039]], [$shelf->getRanobedbId(), array_column(self::seriesOf($shelf), 0)], 'It is linked, with its series');
    }

    /**
     * @return iterable<string, array{string, string, list<string>, bool}> the name, the folder, the titles
     */
    public static function links(): iterable
    {
        yield 'the title' => ['Saga', 'Folder', ['Saga'], true];
        yield 'the folder' => ['My saga', 'Saga', ['Saga'], true];
        yield 'written in another way' => ['re zero', 'Folder', ['Re:ZERO'], true];
        yield 'another title' => ['Ookami', 'Folder', ['Wolf', 'Ookami'], true];
        yield 'before a colon' => ['Saga', 'Folder', ['Saga: The Long Road'], true];
        yield 'before a bracket' => ['Saga', 'Folder', ['Saga (Light Novel)'], true];
        yield 'before a dash' => ['Saga', 'Folder', ['Saga - The Long Road'], true];
        yield 'before a comma' => ['Saga', 'Folder', ['Saga, or the Long Road'], true];
        yield 'before an exclamation mark, which the name can have' => ['Saga!', 'Folder', ['Saga! The Long Road'], true];
        yield 'a final "series" in the name' => ['Saga Series', 'Folder', ['Saga'], true];
        yield 'a final "series" in the title' => ['Saga', 'Folder', ['Saga Series'], true];
        yield 'the title only holds the name' => ['Saga', 'Saga', ['The Saga of the North'], false];
        yield 'the name is after the colon' => ['The Long Road', 'Folder', ['Saga: The Long Road'], false];
        yield 'neither letters nor numbers' => ['!!!', '…', ['???'], false];
    }

    /**
     * @param list<string> $titles
     */
    #[DataProvider('links')]
    public function testWhenTheLinkToRanobeDbIsCertain(string $name, string $folder, array $titles, bool $isCertain): void
    {
        $shelf = $this->addShelf(5, $folder, ranobedbId: 9)->setName($name);
        $this->ranobeDb = ['/series/9' => new JsonMockResponse(['series' => ['id' => 9, 'lang' => 'en', 'title' => $titles[0], 'titles' => array_map(static fn (string $title): array => ['title' => $title, 'romaji' => null], $titles), 'anilist_id' => 39115, 'books' => []]])];

        $this->assertSame($isCertain ? $titles[0] : null, $this->matcher()->readSeries($shelf)->certain()?->title);
        $shelf->setRanobedbManual(true);
        $this->assertSame($titles[0], $this->matcher()->readSeries($shelf)->certain()?->title, 'An admin chose this one');
    }

    public function testASeriesThatOnlyHoldsTheNameIsNotTrusted(): void
    {
        $this->addShelf(5, 'Wolf');
        $this->ranobeDb = ['/series?q=Wolf&' => new JsonMockResponse(['series' => [['id' => 677, 'title' => 'Spice and Wolf']]])] + $this->ranobeDb;

        $this->assertNull($this->find());
        $this->assertSame(677, $this->shelves[5]->getRanobedbId(), 'As before, it is linked for the new volumes');
        $this->assertSame(['/v1/series/search?q=Wolf&type=novel&limit=10'], $this->asked);
    }

    public function testByItsNameThenByItsFolder(): void
    {
        $this->addShelf(5, 'Spice & Wolf (Novel)')->setName('Wolves');
        $this->ranobeDb = ['/series?' => new JsonMockResponse(['series' => []])];

        $this->assertSame(84752, $this->find());
        $this->assertSame(['/v1/series/search?q=Wolves&type=novel&limit=10', '/v1/series/search?q=Spice%20%26%20Wolf&type=novel&limit=10'], $this->asked);
    }

    /**
     * @return iterable<string, array{JsonMockResponse}> what MangaBaka has for the entry of AniList
     */
    public static function otherAnswers(): iterable
    {
        $novel = self::novelRow(0);

        yield 'nothing' => [new JsonMockResponse(['status' => 404, 'message' => 'NOT_FOUND'], ['http_code' => 404])];
        yield 'a manga' => [new JsonMockResponse(['data' => ['series' => [['type' => 'manga'] + $novel]]])];
        yield 'two novels' => [new JsonMockResponse(['data' => ['series' => [$novel, ['id' => 7] + $novel]]])];
    }

    #[DataProvider('otherAnswers')]
    public function testByItsNameWhenTheEntryOfAnilistDoesNotSay(JsonMockResponse $answer): void
    {
        $this->addShelf(5, 'Spice and Wolf');
        $this->answers['/v1/source/anilist/39115'] = $answer;

        $this->assertSame(84752, $this->find());
        $this->assertCount(2, $this->asked);
    }

    public function testAMangaWithTheSameTitleIsRefused(): void
    {
        $this->addShelf(5, 'Spice Manga');
        $this->ranobeDb = ['/series?' => new JsonMockResponse(['series' => []])];
        $this->answers['/v1/series/search?q=Spice'] = new JsonMockResponse(['data' => [['id' => 7, 'state' => 'active', 'type' => 'manga', 'title' => 'Spice Manga']]]);

        $this->assertNull($this->find());
    }

    public function testRanobeDbDoesNotAnswer(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf');
        self::addSeries($shelf, 677, 'Spice and Wolf', ['Vol. 1' => 20200101]);

        foreach ([['error' => 'Host unreachable'], ['http_code' => 500], ['http_code' => 429]] as $info) {
            $this->ranobeDb = ['/series/677' => new MockResponse('', $info)];
            try {
                $this->matcher()->readSeries($shelf);
                $this->fail('It is not the same as no series.');
            } catch (MetadataException $e) {
                $this->assertSame('RanobeDB does not answer: try again later.', $e->getMessage(), 'Not an error of MangaBaka, which would stop a refresh');
            }
        }
        $this->assertSame([677, [[677, 'main', ['Vol. 1']]]], [$shelf->getRanobedbId(), self::seriesOf($shelf)]);
    }

    public function testAnotherSeriesOnRanobeDbDuringTheRequests(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf');
        $this->meanwhile['/series/677'] = static fn () => self::addSeries($shelf, 9, 'Saga', ['Vol. 1' => 20200101]);

        $this->assertFalse($this->matcher()->readSeries($shelf));
        $this->assertSame([9, [[9, 'main', ['Vol. 1']]]], [$shelf->getRanobedbId(), self::seriesOf($shelf)], 'The one an admin wrote stays');
    }

    public function testAShelfThatIsDeletedDuringTheRequests(): void
    {
        $shelf = $this->addShelf(5, 'Spice and Wolf');
        $this->meanwhile['/series/677'] = function (): void {
            unset($this->shelves[5]);
        };

        $this->assertFalse($this->matcher()->readSeries($shelf));
    }

    private function find(): ?int
    {
        $matcher = $this->matcher();

        return $matcher->find($this->shelves[5], $matcher->readSeries($this->shelves[5])->certain());
    }
}
