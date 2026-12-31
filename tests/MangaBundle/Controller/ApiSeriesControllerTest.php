<?php

namespace App\Tests\MangaBundle\Controller;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Controller\ApiSeriesController;
use App\MangaBundle\Controller\ApiSettingsController;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Model\Api\SeriesBulkInput;
use App\MangaBundle\Model\Api\SeriesIdsInput;
use App\MangaBundle\Model\Api\SeriesInput;
use App\MangaBundle\Model\Api\SettingsInput;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\LibraryContent;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Service\MetadataRefreshStarter;
use App\MangaBundle\Service\PlainNumberUpdater;
use App\MangaBundle\Service\ReadingMarks;
use App\MangaBundle\Service\SeriesView;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;

/**
 * What changes the series of a library, one or several, and the settings they share, with the tables in memory.
 */
class ApiSeriesControllerTest extends TestCase
{
    use MangaDatabaseTrait;

    private User $user;

    /** @var array<int, SeriesMetadata> */
    private array $metadata = [];

    protected function setUp(): void
    {
        $this->user = new User();
    }

    public function testATitleThatChangesIsLocked(): void
    {
        $series = $this->series('A', []);

        $this->edit($series, new SeriesInput(ReadingMode::Strip, ReadingDirection::LeftToRight, ' A '));
        $this->assertSame([[], ReadingMode::Strip, ReadingDirection::LeftToRight], [$this->metadata, $series->getReadingMode(), $series->getReadingDirection()]);

        $this->edit($series, new SeriesInput(ReadingMode::Automatic, ReadingDirection::Automatic, ' A better title '));
        $this->assertSame('A better title', $series->getTitle());
        $this->assertSame(['title'], $this->metadata[$series->getId()]->getLockedFields());
    }

    public function testWhereASeriesComesFrom(): void
    {
        $series = $this->series('A', []);
        $edit = fn (?string $url) => $this->edit($series, new SeriesInput(ReadingMode::Automatic, ReadingDirection::Automatic, 'A', originalUrl: $url));

        $edit(' https://example.com/title/1 ');
        $this->assertSame('https://example.com/title/1', $series->getOriginalUrl());
        $this->assertSame([], $this->metadata, 'Nothing to lock: MangaBaka does not change it');

        $edit(null);
        $this->assertNull($series->getOriginalUrl());
    }

    public function testWhoTranslatedASeries(): void
    {
        $series = $this->series('A', []);
        $edit = fn (?string $group) => $this->edit($series, new SeriesInput(ReadingMode::Automatic, ReadingDirection::Automatic, 'A', translationGroup: $group));

        $edit(' Some Scans ');
        $this->assertSame('Some Scans', $series->getTranslationGroup());

        $edit(' ');
        $this->assertNull($series->getTranslationGroup());
    }

    public function testANameWithOnlyANumberInASeries(): void
    {
        $series = $this->series('A', ['001.cbz', '002.cbz', '003.zip', 'v04.cbz', 'Ch. 5.cbz', 'Extra.cbz', '007.cbz', '008.cbz']);
        $this->part($series, '002.cbz')->setLockedFields(['kind']);
        $this->part($series, '007.cbz')->setState(DiskState::Missing);
        $this->part($series, '008.cbz')->setState(DiskState::Ignored);

        $this->edit($series, new SeriesInput(ReadingMode::Automatic, ReadingDirection::Automatic, 'A', PlainNumber::Chapter));

        $this->assertSame(PlainNumber::Chapter, $series->getPlainNumber());
        $this->assertSame(['002.cbz' => 'volume', 'v04.cbz' => 'volume', '001.cbz' => 'chapter', '003.zip' => 'chapter', 'Ch. 5.cbz' => 'chapter', 'Extra.cbz' => 'chapter', '007.cbz' => 'chapter'], $this->kinds($series), 'In their new order. Not the locked one, nor the ones whose name says it');
        $this->assertSame(PartKind::Chapter, $this->part($series, '008.cbz')->getKind(), 'For when it is restored');

        $this->edit($series, new SeriesInput(ReadingMode::Automatic, ReadingDirection::Automatic, 'A'));
        $this->assertNull($series->getPlainNumber());
        $this->assertSame(['001.cbz' => 'volume', '002.cbz' => 'volume', 'v04.cbz' => 'volume', 'Extra.cbz' => 'volume', '003.zip' => 'chapter', 'Ch. 5.cbz' => 'chapter', '007.cbz' => 'volume'], $this->kinds($series), 'As the library: automatic');
    }

    public function testTheSettingsOfTheLibrary(): void
    {
        $series = $this->series('A', ['001.cbz', '002.zip']);
        $own = $this->series('B', ['001.cbz'])->setPlainNumber(PlainNumber::Volume);
        $away = $this->series('C', ['001.cbz'], 2);
        $controller = new ApiSettingsController();
        $controller->setContainer(new Container());
        $controller->setLibrary($this->library());

        $starter = $this->createMock(MetadataRefreshStarter::class);
        $starter->expects($this->once())->method('startAgain')->with($this->library());
        $edit = fn (SettingsInput $input): array => self::json($controller->edit($input, new PlainNumberUpdater($this->seriesRepository(), $this->partRepository()), $starter, $this->entityManager()));

        $answer = $edit(new SettingsInput(LibraryContent::Manhwa, ReadingMode::Strip, ReadingDirection::LeftToRight, PlainNumber::Chapter));

        $this->assertSame(['content' => 'manhwa', 'reading_mode' => 'strip', 'reading_direction' => 'ltr', 'plain_number' => 'chapter'], $answer);
        $this->assertSame([ReadingMode::Strip, ReadingMode::Automatic], [$series->resolveReadingMode(), $away->resolveReadingMode()]);
        $this->assertSame([ReadingDirection::LeftToRight, ReadingDirection::Automatic], [$series->resolveReadingDirection(), $away->resolveReadingDirection()]);
        $this->assertSame([['001.cbz' => 'chapter', '002.zip' => 'chapter'], ['001.cbz' => 'volume'], ['001.cbz' => 'volume']], array_map($this->kinds(...), [$series, $own, $away]));
        $this->assertSame(1, $this->flushes);

        // The same contents: nothing is looked for again
        $edit(new SettingsInput(LibraryContent::Manhwa, ReadingMode::Automatic, ReadingDirection::LeftToRight, PlainNumber::Chapter));
    }

    public function testTheSameReadingModeForSeveral(): void
    {
        $ids = [$this->series('A', [])->getId(), $this->series('B', [])->getId(), $this->series('C', [], 2)->getId(), $this->series('D', [])->setState(DiskState::Ignored)->getId()];

        $answer = self::json($this->controller()->editSeveral(new SeriesBulkInput([...$ids, 99], ReadingMode::Strip)));

        $this->assertSame(['series' => [$ids[0], $ids[1]]], $answer, 'Not of another library, nor ignored');
        $this->assertSame([ReadingMode::Strip, ReadingMode::Strip, ReadingMode::Automatic, ReadingMode::Automatic], array_map(fn (int $id): ReadingMode => $this->series[$id]->getReadingMode(), $ids));

        $this->controller()->editSeveral(new SeriesBulkInput([$ids[0]], readingDirection: ReadingDirection::RightToLeft));

        $this->assertSame([ReadingMode::Strip, ReadingDirection::RightToLeft], [$this->series[$ids[0]]->getReadingMode(), $this->series[$ids[0]]->getReadingDirection()], 'What is not in the request stays');
        $this->assertSame(ReadingDirection::Automatic, $this->series[$ids[1]]->getReadingDirection());
    }

    public function testEachUserMarksTheirOwn(): void
    {
        $series = $this->series('A', ['Chapter 1.zip', 'Chapter 2.zip']);
        $other = $this->series('B', ['Chapter 1.zip'], 2);
        $this->part($series, 'Chapter 2.zip')->setState(DiskState::Missing);
        $someone = new User();
        $this->save(new Progress($this->part($series, 'Chapter 1.zip'), $someone)->read(3));
        $input = new SeriesIdsInput([$series->getId(), $other->getId()]);
        $of = fn (User $user): array => array_values(array_map(static fn (Progress $row): array => [$row->getPart()->getPath(), $row->getPage(), $row->isFinished()], array_filter($this->progress, static fn (Progress $row): bool => $row->getUser() === $user)));

        $this->assertSame(['series' => [$series->getId()]], self::json($this->controller()->mark($this->user, $input, 'read', $this->partRepository(), $this->marks())));
        $this->assertSame([['Chapter 1.zip', 1, true], ['Chapter 2.zip', 1, true]], $of($this->user), 'Also the one that is gone, for when it comes back');

        $this->controller()->mark($this->user, $input, 'unread', $this->partRepository(), $this->marks());
        $this->assertSame([[], [['Chapter 1.zip', 3, false]]], [$of($this->user), $of($someone)]);
    }

    /**
     * @param list<string> $paths of its parts, as a scan adds them
     */
    private function series(string $path, array $paths, int $library = 1): Series
    {
        $this->save($series = new Series($this->library($library), $path));
        $parts = [];
        foreach ($paths as $name) {
            $this->save($parts[] = $part = new Part($series, $name, PartType::Archive));
            $read = PartName::of($part);
            $part->setKind($read->kind ?? $series->resolvePlainNumber()->kind($name))->setNumber($read->number);
        }
        PartOrder::apply($parts);

        return $series;
    }

    private function part(Series $series, string $path): Part
    {
        return array_find($this->parts, static fn (Part $part): bool => $part->getSeries() === $series && $part->getPath() === $path) ?? $this->fail("No part $path");
    }

    /**
     * @return array<string, string> by path, in the order of the series
     */
    private function kinds(Series $series): array
    {
        $kinds = [];
        foreach ($this->partRepository()->findBySeries($series) as $part) {
            $kinds[$part->getPath()] = $part->getKind()->value;
        }

        return $kinds;
    }

    private function edit(Series $series, SeriesInput $input): void
    {
        $metadata = $this->createStub(SeriesMetadataRepository::class);
        $metadata->method('findOrNew')->willReturnCallback(fn (Series $item): SeriesMetadata => $this->metadata[$item->getId()] ??= new SeriesMetadata($item));

        $this->controller()->edit($this->user, $series, $input, new PlainNumberUpdater($this->seriesRepository(), $this->partRepository()), $metadata);
    }

    private function marks(): ReadingMarks
    {
        return new ReadingMarks($this->progressRepository(), $this->entityManager());
    }

    private function controller(): ApiSeriesController
    {
        $controller = new ApiSeriesController($this->createConfiguredStub(SeriesView::class, ['detail' => []]), $this->seriesRepository(), $this->entityManager());
        $controller->setContainer(new Container());
        $controller->setLibrary($this->library());

        return $controller;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
