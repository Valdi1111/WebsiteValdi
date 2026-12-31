<?php

namespace App\Tests\CoreBundle\Model\Metadata;

use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use PHPUnit\Framework\TestCase;

/**
 * What is read from a series of MangaBaka, on an answer cut down from a real one.
 */
class MetadataSeriesTest extends TestCase
{
    public function testASeries(): void
    {
        $series = MetadataSeries::read(self::row());

        $this->assertSame([1995, "Frieren: Beyond Journey's End", '葬送のフリーレン'], [$series->id, $series->title, $series->nativeTitle]);
        $this->assertSame(['Frieren: Beyond Journey’s End', 'Frieren', "Frieren: Beyond Journey's End", 'Sousou no Frieren', '葬送のフリーレン'], $series->titles);
        $this->assertSame(['manga', MetadataStatus::Hiatus, 2020, 147, 15, 87.1], [$series->type, $series->status, $series->year, $series->totalChapters, $series->totalVolumes, $series->rating]);
        $this->assertSame([ContentRating::Safe, true], [$series->contentRating, $series->licensed]);
        $this->assertSame([['Kanehito Yamada'], ['Tsukasa Abe']], [$series->authors, $series->artists]);
        $this->assertSame(['Fantasy', 'Slice of Life'], $series->genres, 'Neither the other tags, nor a genre that says how it ends');
        $this->assertStringEndsWith("(Source: VIZ Media)\n\nNotes:\n- Winner of the Grand Prize at the 14th Manga Taisho Awards.", $series->description);
        $this->assertStringStartsWith('https://cdn.mangabaka.org/plain/w{width}/', $series->cover);
        $this->assertSame([126287, 118586], [$series->malId, $series->anilistId]);
    }

    /**
     * `title`, `year` and `genres` are deprecated: each one is used only without what replaces it.
     */
    public function testTheDeprecatedFields(): void
    {
        $series = MetadataSeries::read(['titles' => null, 'published' => null, 'tags_v2' => null, 'year' => 2019, 'genres' => ['slice_of_life', 'sci-fi']] + self::row());

        $this->assertSame(['Frieren: Beyond Journey’s End', 2019, ['slice_of_life', 'sci-fi']], [$series->title, $series->year, $series->genres]);

        $row = self::row();
        unset($row['title'], $row['year'], $row['genres']);
        $this->assertSame([1995, 2020], [MetadataSeries::read($row)->id, MetadataSeries::read($row)->year]);
    }

    public function testTheOtherSeriesOfTheSaga(): void
    {
        $row = ['id' => 1, 'title' => 'A', 'type' => 'novel'];

        $this->assertSame([2, 3, 4, 5], MetadataSeries::read(['relationships' => ['sequel' => [2, 3], 'adaptation' => [9], 'prequel' => [4], 'side_story' => [2], 'spin_off' => [5, null], 'main_story' => [8]]] + $row)->related);
        $this->assertSame([], MetadataSeries::read(['relationships' => null] + $row)->related);
    }

    public function testWhatIsNotKnown(): void
    {
        $series = MetadataSeries::read(['id' => 1, 'title' => 'A', 'type' => 'other', 'status' => 'unknown', 'content_rating' => 'new_value', 'is_licensed' => null, 'total_chapters' => null, 'rating' => null, 'cover' => ['url_template' => 'https://example.com/{width}.jpg']]);

        $this->assertEquals(new MetadataSeries(1, 'A', ['A'], type: 'other'), $series, 'Nor an image of another site');
    }

    public function testAnotherShape(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        MetadataSeries::read(['id' => '1', 'title' => 'A', 'type' => 'manga']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/mangabaka/series-1995.json'), true, flags: JSON_THROW_ON_ERROR)['data'];
    }
}
