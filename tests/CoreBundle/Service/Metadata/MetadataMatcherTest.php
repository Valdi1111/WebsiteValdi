<?php

namespace App\Tests\CoreBundle\Service\Metadata;

use App\CoreBundle\Service\Metadata\MetadataMatcher;
use App\Tests\CoreBundle\MangaBakaTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * A series is matched only when it is certain.
 */
class MetadataMatcherTest extends TestCase
{
    use MangaBakaTestTrait;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    /**
     * @return iterable<string, array{string, ?int}> the name, the id of MangaBaka
     */
    public static function names(): iterable
    {
        yield 'its title' => ['Solo Leveling', 3397];
        yield 'written in another way' => ['solo_leveling (2018) [Digital]', 3397];
        yield 'another title of it' => ['I Level Up Alone', 3397];
        yield 'in its language' => ['나 혼자만 레벨업', 3397];
        yield 'the title of another result' => ['Solo Leveling - Ragnarok', 1252];
        yield 'only a part of a title' => ['Leveling', null];
    }

    #[DataProvider('names')]
    public function testTheNameOfASeries(string $name, ?int $id): void
    {
        $this->answers = ['/v1/series/search' => [self::fixture('search.json')]];

        $this->assertSame($id, $this->find([$name]));
    }

    /**
     * @return iterable<string, array{list<string>, ?int}> the types the series can have, the id of MangaBaka
     */
    public static function types(): iterable
    {
        yield 'both: not certain' => [['manhwa', 'manga'], null];
        yield 'manhwa' => [['manhwa'], 3397];
        yield 'manga' => [['manga'], 1252];
        yield 'neither of them' => [['manhua'], null];
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('types')]
    public function testAManhwaAndAMangaWithTheSameTitle(array $types, ?int $id): void
    {
        $answer = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/mangabaka/search.json'), true, flags: JSON_THROW_ON_ERROR);
        $answer['data'][1]['titles'][] = ['title' => 'SOLO LEVELING', 'language' => 'en', 'traits' => [], 'is_primary' => false];
        $answer['data'][1]['type'] = 'manga';
        $this->answers = ['/v1/series/search' => [new JsonMockResponse($answer)]];

        $this->assertSame($id, $this->find(['Solo Leveling'], $types));
    }

    public function testTheNamesInTheirOrder(): void
    {
        $this->answers = [
            '/v1/series/search?q=Only%20I' => [new JsonMockResponse(['data' => []])],
            '/v1/series/search?q=Solo%20Leveling' => [self::fixture('search.json')],
        ];

        $this->assertSame(3397, $this->find(['Only I', 'Solo Leveling']));
        $this->assertCount(2, $this->asked);
    }

    public function testANameWithoutLettersIsNotSearched(): void
    {
        $this->assertNull($this->find(['!!!']));
        $this->assertSame([], $this->asked);
    }

    /**
     * @param list<string>  $names
     * @param ?list<string> $types the ones the series can have, null for any
     */
    private function find(array $names, ?array $types = null): ?int
    {
        return new MetadataMatcher($this->client())->find($names, static fn (?string $type): bool => $types === null || in_array($type, $types, true));
    }
}
