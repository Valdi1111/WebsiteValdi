<?php

namespace App\Tests\MangaBundle\Controller;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Controller\ApiPartsController;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Api\PartInput;
use App\MangaBundle\Model\Api\PartsInput;
use App\MangaBundle\Model\Api\ProgressInput;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\ListEntryView;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PageSizeReader;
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

        $part = $this->json($this->controller()->get($this->user, $this->parts[3], new PageSizeReader(new ArrayAdapter())));

        $this->assertSame(['Chapter 2', 2], [$part['label'], $part['page_count']]);
        $this->assertSame([['width' => 20, 'height' => 90], ['width' => 20, 'height' => 80]], $part['pages']);
        $this->assertSame('vertical', $part['automatic_mode']);
        $this->assertSame(['id' => 1, 'title' => 'A', 'reading_mode' => 'auto'], $part['series']);
        $this->assertSame(['id' => 2, 'label' => 'Chapter 1'], $part['previous']);
        $this->assertSame(['id' => 5, 'label' => 'Chapter 4'], $part['next'], 'Not the broken one');
        $this->assertSame([2, 0.25, false], [$part['progress']['page'], $part['progress']['offset'], $part['progress']['finished']]);
        $this->assertNotSame('', $part['version']);

        $first = $this->json($this->controller()->get($this->user, $this->parts[2], new PageSizeReader(new ArrayAdapter())));
        $this->assertNull($first['previous']);
        $this->assertNull($first['progress']);
    }

    public function testAPartWithoutImagesIsNotOpened(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['notes.txt' => 'x']);

        try {
            $this->controller()->get($this->user, $this->parts[2], new PageSizeReader(new ArrayAdapter()));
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

    private function controller(): ApiPartsController
    {
        $covers = new CoverUrlGenerator($this->createConfiguredStub(CacheManager::class, ['getBrowserPath' => '/cover']));
        $controller = new ApiPartsController(
            $this->entityManager(),
            $this->partRepository(),
            $this->progressRepository(),
            new MangaFolder(),
            new SeriesView($this->seriesRepository(), $this->partRepository(), $this->progressRepository(), $covers, $this->createStub(ListEntryView::class), new NewVolumeFinder(new MockClock())),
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
