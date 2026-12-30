<?php

namespace App\Tests\MangaBundle\Controller;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Controller\ApiPartsController;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Api\PartInput;
use App\MangaBundle\Model\Api\PartsBulkInput;
use App\MangaBundle\Model\Api\PartsInput;
use App\MangaBundle\Model\Api\ProgressInput;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\LibraryContent;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PageSizeReader;
use App\MangaBundle\Service\ReadingMarks;
use App\MangaBundle\Service\Release\NewVolumeFinder;
use App\MangaBundle\Service\SeriesView;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;

/**
 * The actions on the parts, called directly with the tables in memory: a series with four chapters, of which the third
 * is broken. MangaRoutesTest covers the roles and the image of a page.
 */
class ApiPartsControllerTest extends KernelTestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;
    private User $user;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->user = new User();
        $this->save($series = new Series($this->library(folder: $this->fixture->root), 'A'));
        for ($number = 1; $number <= 4; ++$number) {
            $this->fixture->archive("A/Chapter $number.zip", ['1.jpg' => MangaFixture::image('a', 20, 90), '2.jpg' => MangaFixture::image('b', 20, 80)]);
            // Ids 2 to 5
            $this->save(new Part($series, "Chapter $number.zip", PartType::Archive)->setNumber($number)->setPosition($number)->setContent(2, 100, 1));
        }
        $this->parts[4]->setContent(0, 100, 1, 'Broken.');
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    public function testWhatTheReaderGets(): void
    {
        $this->controller()->progress($this->user, $this->parts[3], new ProgressInput(2, offset: 0.25));

        $part = $this->json($this->open($this->parts[3]));

        $this->assertSame(['Chapter 2', 2], [$part['label'], $part['page_count']]);
        $this->assertSame([['width' => 20, 'height' => 90], ['width' => 20, 'height' => 80]], $part['pages']);
        $this->assertSame(['strip', 'ltr'], [$part['reading_mode'], $part['reading_direction']]);
        $this->assertSame(['id' => 1, 'title' => 'A'], $part['series']);
        $this->assertSame(['id' => 2, 'label' => 'Chapter 1'], $part['previous']);
        $this->assertSame(['id' => 5, 'label' => 'Chapter 4'], $part['next'], 'Not the broken one');
        $this->assertSame([2, 0.25, false], [$part['progress']['page'], $part['progress']['offset'], $part['progress']['finished']]);
        $this->assertNotSame('', $part['version']);

        $first = $this->json($this->open($this->parts[2]));
        $this->assertNull($first['previous']);
        $this->assertNull($first['progress']);
    }

    public function testAManhwaInPagesGoesFromLeftToRight(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg' => MangaFixture::image('a', 20, 30), '2.jpg' => MangaFixture::image('b', 20, 30)]);

        $this->assertSame(['pages', 'rtl'], $this->reading($this->parts[2]));
        $this->assertSame(['pages', 'ltr'], $this->reading($this->parts[2], 'manhwa'));

        $this->library()->setContent(LibraryContent::Manhwa);
        $this->assertSame(['pages', 'ltr'], $this->reading($this->parts[2]), 'Not matched, in a library of manhwa');
        $this->assertSame(['pages', 'rtl'], $this->reading($this->parts[2], 'manga'), 'What MangaBaka says comes first');
    }

    public function testTheSettingsOfTheSeriesThenOfTheLibrary(): void
    {
        $this->library()->setReadingDirection(ReadingDirection::RightToLeft);
        $this->assertSame(['strip', 'rtl'], $this->reading($this->parts[2]), 'The mode is still the one of the pages');

        $this->library()->setReadingMode(ReadingMode::Pages);
        $this->assertSame(['pages', 'rtl'], $this->reading($this->parts[2], 'manhwa'));

        $this->series[1]->setReadingMode(ReadingMode::Strip)->setReadingDirection(ReadingDirection::LeftToRight);
        $this->assertSame(['strip', 'ltr'], $this->reading($this->parts[2]));
    }

    public function testTheReaderSkipsWhatIsMissing(): void
    {
        $this->parts[2]->setState(DiskState::Missing);
        $this->parts[4]->setContent(2, 100, 1)->setState(DiskState::Missing);
        PartOrder::apply($this->parts);

        $part = $this->json($this->open($this->parts[3]));

        $this->assertSame([null, ['id' => 5, 'label' => 'Chapter 4']], [$part['previous'], $part['next']]);
        $this->assertSame(['present', false, []], [$part['state'], $part['convertible'], $part['locked']]);

        $part = $this->json($this->open($this->parts[5]));
        $this->assertNull($part['next'], 'The missing ones are after it in the list');
    }

    public function testAPartWithoutImagesIsNotOpened(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['notes.txt' => 'x']);

        try {
            $this->open($this->parts[2]);
            $this->fail();
        } catch (MangaException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
        }
    }

    public function testTheProgress(): void
    {
        $part = $this->parts[2];
        $this->controller()->progress($this->user, $part, new ProgressInput(1));
        $this->assertSame([1, false], [$this->progress[2]->getPage(), $this->progress[2]->isFinished()]);

        $this->controller()->progress($this->user, $part, new ProgressInput(2, true));
        $this->controller()->progress($this->user, $part, new ProgressInput(1));

        $this->assertSame([1, true], [$this->progress[2]->getPage(), $this->progress[2]->isFinished()], 'Read again: it stays finished');
        $this->assertCount(1, $this->progress);
    }

    public function testMarkAsReadAndUnread(): void
    {
        $this->controller()->progress($this->user, $this->parts[2], new ProgressInput(2, offset: 0.5));

        $this->assertSame(['parts' => [2, 3]], $this->json($this->controller()->mark($this->user, new PartsInput([2, 3, 99]), 'read')));
        $this->assertSame([2 => true, 3 => true], array_map(static fn ($progress): bool => $progress->isFinished(), $this->progress));
        $this->assertSame([1, 0.0], [$this->progress[2]->getPage(), $this->progress[2]->getPageOffset()], 'From the start when it is opened again');

        $this->controller()->mark($this->user, new PartsInput([2, 5]), 'unread');
        $this->assertSame([3], array_keys($this->progress));
    }

    public function testThePartsOfAnotherLibraryAreNotMarked(): void
    {
        $this->save($series = new Series($this->library(2), 'B'));
        $this->save($other = new Part($series, 'Chapter 1.zip', PartType::Archive));
        $this->progress[$other->getId()] = $progress = new Progress($other, $this->user)->read(3);

        foreach (['read', 'unread'] as $type) {
            $this->assertSame(['parts' => [2]], $this->json($this->controller()->mark($this->user, new PartsInput([2, $other->getId()]), $type)));
        }

        $this->assertSame([$other->getId() => $progress], $this->progress);
        $this->assertSame([3, false], [$progress->getPage(), $progress->isFinished()]);
    }

    public function testACorrectionMovesTheOthers(): void
    {
        $series = $this->json($this->controller()->edit($this->user, $this->parts[5], new PartInput(PartKind::Volume, 1.5, 1)));

        $this->assertSame(['Volume 1.5', 'Chapter 1', 'Chapter 2', 'Chapter 3'], array_column($series['parts'], 'label'));
        $this->assertSame([1, 2, 3, 4], array_column($series['parts'], 'position'));
        $this->assertSame([1, null, null, null], array_column($series['parts'], 'fixed_position'));

        $series = $this->json($this->controller()->edit($this->user, $this->parts[5], new PartInput(PartKind::Chapter)));
        $this->assertSame(['Chapter 1', 'Chapter 2', 'Chapter 3', 'Chapter 4'], array_column($series['parts'], 'label'), 'The name, without a number');
        $this->assertNull($series['parts'][3]['number']);
    }

    public function testACorrectionIsLocked(): void
    {
        $part = $this->parts[2]->setLockedFields(['description']);
        $edit = fn (PartInput $input): array => $this->json($this->controller()->edit($this->user, $part, $input))['parts'];

        $this->assertSame(['description'], $edit(new PartInput(PartKind::Chapter, 1))[0]['locked'], 'Nothing changed');
        $this->assertSame(['description', 'number'], $edit(new PartInput(PartKind::Chapter, 1.5))[0]['locked']);
        $edit(new PartInput(PartKind::Volume, 1.5));
        $this->assertSame(['description', 'kind', 'number'], $part->getLockedFields(), 'The one that was locked stays');

        $edit(new PartInput(PartKind::Chapter, 7, locked: ['kind', 'pages', 'cover']));
        $this->assertSame(['description', 'kind'], $part->getLockedFields(), 'What the form says, for its own fields only');
        $edit(new PartInput(PartKind::Chapter, 7, locked: []));
        $this->assertSame(['description'], $part->getLockedFields());
    }

    public function testTheSameKindForSeveral(): void
    {
        $this->save($series = new Series($this->library(2), 'B'));
        $this->save($other = new Part($series, 'Chapter 1.zip', PartType::Archive));

        $this->assertSame(['parts' => [3, 5]], $this->json($this->controller()->editSeveral(new PartsBulkInput([3, 5, $other->getId(), 99], PartKind::Volume))));

        $this->assertSame([3 => 1, 5 => 2, 2 => 3, 4 => 4], array_map(static fn (Part $part): int => $part->getPosition(), array_replace([3 => null, 5 => null, 2 => null, 4 => null], array_intersect_key($this->parts, [2 => 0, 3 => 0, 4 => 0, 5 => 0]))), 'The volumes are first');
        $this->assertSame([['kind'], [], PartKind::Chapter], [$this->parts[3]->getLockedFields(), $this->parts[2]->getLockedFields(), $other->getKind()]);
        $this->assertTrue($this->parts[3]->isCounted());
    }

    public function testSeveralLeftOutOfTheCount(): void
    {
        $counted = fn (): array => array_map(fn (int $id): bool => $this->parts[$id]->isCounted(), [2, 3, 5]);

        $this->controller()->editSeveral(new PartsBulkInput([3, 5], counted: false));
        $this->assertSame([true, false, false], $counted());
        $this->assertSame([PartKind::Chapter, []], [$this->parts[3]->getKind(), $this->parts[3]->getLockedFields()], 'The kind stays, without a lock');

        $this->controller()->editSeveral(new PartsBulkInput([3], counted: true));
        $this->assertSame([true, true, false], $counted());
    }

    /**
     * @return array{string, string} the mode and the direction the reader uses
     */
    private function reading(Part $part, ?string $type = null): array
    {
        $detail = $this->json($this->open($part, $type));

        return [$detail['reading_mode'], $detail['reading_direction']];
    }

    /**
     * @param ?string $type of the series on MangaBaka
     */
    private function open(Part $part, ?string $type = null): Response
    {
        $metadata = $this->createConfiguredStub(SeriesMetadata::class, ['getType' => $type]);
        $repository = $this->createConfiguredStub(SeriesMetadataRepository::class, ['find' => $metadata]);

        return $this->controller()->get($this->user, $part, new PageSizeReader(new ArrayAdapter()), $repository);
    }

    private function controller(): ApiPartsController
    {
        $covers = new CoverUrlGenerator($this->createConfiguredStub(CacheManager::class, ['getBrowserPath' => '/cover', 'isStored' => true]));
        $controller = new ApiPartsController(
            $this->entityManager(),
            $this->partRepository(),
            $this->progressRepository(),
            new MangaFolder(),
            new SeriesView($this->seriesRepository(), $this->partRepository(), $this->progressRepository(), $this->metadataView($covers), new NewVolumeFinder(new MockClock())),
            new ReadingMarks($this->progressRepository(), $this->entityManager()),
        );
        $container = new Container();
        $container->set('serializer', static::getContainer()->get('serializer'));
        $controller->setContainer($container);
        $controller->setLibrary($this->library());

        return $controller;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
