<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Model\LibraryContent;
use App\MangaBundle\Service\MetadataMatcher;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * A series is matched only when it is certain.
 */
class MetadataMatcherTest extends TestCase
{
    use MetadataTestTrait;

    /**
     * @return iterable<string, array{string, ?int}> the folder, the id of MangaBaka
     */
    public static function folders(): iterable
    {
        yield 'its title' => ['Solo Leveling', 3397];
        yield 'written in another way' => ['solo_leveling (2018) [Digital]', 3397];
        yield 'another title of it' => ['I Level Up Alone', 3397];
        yield 'in its language' => ['나 혼자만 레벨업', 3397];
        yield 'the title of another result' => ['Solo Leveling - Ragnarok', 1252];
        yield 'only a part of a title' => ['Leveling', null];
    }

    #[DataProvider('folders')]
    public function testTheFolderOfASeries(string $folder, ?int $id): void
    {
        $this->answers = ['/v1/series/search' => [self::fixture('search.json')]];

        $this->assertSame($id, $this->matcher()->find($this->addSeries(5, $folder)));
    }

    /**
     * @return iterable<string, array{LibraryContent, ?int}> what the library holds, the id of MangaBaka
     */
    public static function contents(): iterable
    {
        yield 'mixed: not certain' => [LibraryContent::Mixed, null];
        yield 'manhwa' => [LibraryContent::Manhwa, 3397];
        yield 'manga' => [LibraryContent::Manga, 1252];
        yield 'manhua: neither of them' => [LibraryContent::Manhua, null];
    }

    #[DataProvider('contents')]
    public function testAManhwaAndAMangaWithTheSameTitle(LibraryContent $content, ?int $id): void
    {
        $answer = json_decode((string) file_get_contents(__DIR__ . '/../../CoreBundle/Fixtures/mangabaka/search.json'), true, flags: JSON_THROW_ON_ERROR);
        $answer['data'][1]['titles'][] = ['title' => 'SOLO LEVELING', 'language' => 'en', 'traits' => [], 'is_primary' => false];
        $answer['data'][1]['type'] = 'manga';
        $this->answers = ['/v1/series/search' => [new JsonMockResponse($answer)]];
        $series = $this->addSeries(5, 'Solo Leveling');
        $series->getLibrary()->setContent($content);

        $this->assertSame($id, $this->matcher()->find($series));
    }

    public function testTheTitleAnAdminChoseComesFirstThenTheFolder(): void
    {
        $this->answers = [
            '/v1/series/search?q=Only%20I' => [new JsonMockResponse(['data' => []])],
            '/v1/series/search?q=Solo%20Leveling' => [self::fixture('search.json')],
        ];

        $this->assertSame(3397, $this->matcher()->find($this->addSeries(5, 'Solo Leveling')->setTitle('Only I')));
        $this->assertCount(2, $this->asked);
    }

    public function testANameWithoutLettersIsNotSearched(): void
    {
        $this->assertNull($this->matcher()->find($this->addSeries(5, '!!!')));
        $this->assertSame([], $this->asked);
    }

    private function matcher(): MetadataMatcher
    {
        return new MetadataMatcher($this->client());
    }
}
