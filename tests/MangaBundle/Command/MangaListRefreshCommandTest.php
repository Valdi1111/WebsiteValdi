<?php

namespace App\Tests\MangaBundle\Command;

use App\AnimeBundle\Exception\UnsupportedTrackerException;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\MangaBundle\Command\MangaListRefreshCommand;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Model\ListMangaStatus;
use App\MangaBundle\Model\ListMangaType;
use App\MangaBundle\Service\ListLinker;
use App\Tests\AnimeBundle\Service\Tracker\TrackerAnswerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * manga:list:refresh: what the site keeps of each entry of the two trackers, with the real serializer and object mapper,
 * which trackers are read, and its schedule.
 */
class MangaListRefreshCommandTest extends KernelTestCase
{
    use TrackerAnswerTrait;

    public function testMyAnimeList(): void
    {
        [$reading, $planned] = $this->refresh('myanimelist', $this->myAnimeList([
            [
                'node' => ['id' => 121496, 'title' => 'Na Honjaman Level Up', 'alternative_titles' => ['en' => 'Solo Leveling'], 'media_type' => 'manhwa', 'num_volumes' => 0, 'num_chapters' => 179],
                'list_status' => ['status' => 'reading', 'score' => 9, 'num_volumes_read' => 3, 'num_chapters_read' => 110],
            ],
            [
                'node' => ['id' => 2, 'title' => 'Berserk', 'media_type' => 'something_new'],
                'list_status' => ['status' => 'plan_to_read', 'score' => 0, 'num_volumes_read' => 0, 'num_chapters_read' => 0],
            ],
        ]));

        $this->assertSame([121496, 'myanimelist', 'Na Honjaman Level Up', 'Solo Leveling'], [$reading->getId(), $reading->getTracker(), $reading->getTitle(), $reading->getTitleEn()]);
        $this->assertSame([ListMangaStatus::reading, ListMangaType::manhwa], [$reading->getStatus(), $reading->getMediaType()]);
        $this->assertSame([3, 110, 179, 9], [$reading->getNumVolumesRead(), $reading->getNumChaptersRead(), $reading->getNumChapters(), $reading->getScore()]);
        $this->assertSame([0, 0, null], [$planned->getNumVolumesRead(), $planned->getNumChaptersRead(), $planned->getScore()], '0 means no score');
        $this->assertSame(ListMangaType::unknown, $planned->getMediaType());
        $this->assertStringContainsString('/v2/users/user/mangalist?', $this->asked);
        $this->assertStringContainsString('num_volumes,num_chapters,list_status', $this->asked);
    }

    public function testAniList(): void
    {
        $entry = static fn (int $id, string $format, string $country): array => [
            'mediaId' => $id,
            'status' => 'CURRENT',
            'progress' => 110,
            'progressVolumes' => 3,
            'score' => 9,
            'media' => ['id' => $id, 'title' => ['romaji' => 'Na Honjaman Level Up'], 'format' => $format, 'countryOfOrigin' => $country, 'chapters' => 179, 'volumes' => null, 'isAdult' => false],
        ];

        [$manhwa, $novel] = $this->refresh('anilist', $this->aniList([$entry(105398, 'MANGA', 'KR'), $entry(1, 'NOVEL', 'JP')]));

        $this->assertSame(['anilist', 3, 110, 9], [$manhwa->getTracker(), $manhwa->getNumVolumesRead(), $manhwa->getNumChaptersRead(), $manhwa->getScore()]);
        $this->assertSame([ListMangaType::manhwa, ListMangaType::light_novel], [$manhwa->getMediaType(), $novel->getMediaType()]);
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function options(): iterable
    {
        yield 'main tracker, as every night' => [['--tracker' => 'main'], ['anilist']];
        yield 'one tracker' => [['--tracker' => 'myanimelist'], ['myanimelist']];
        yield 'no option' => [[], ['myanimelist', 'anilist']];
    }

    /**
     * @param array<string, string> $options
     * @param list<string>          $expected
     */
    #[DataProvider('options')]
    public function testItReadsTheTrackersOfTheOption(array $options, array $expected): void
    {
        $asked = [];
        $trackers = [];
        foreach (['myanimelist', 'anilist'] as $name) {
            $trackers[$name] = $this->createStub(AnimeTrackerInterface::class);
            $trackers[$name]->method('refreshCache')->willReturnCallback(static function (string $type) use ($name, &$asked): array {
                self::assertSame('manga', $type);
                $asked[] = $name;

                return [];
            });
        }

        $tester = $this->tester($trackers);
        $tester->execute($options);

        $tester->assertCommandIsSuccessful();
        $this->assertSame($expected, $asked);
        $this->assertStringContainsString('40 entries linked to a series or a shelf, 2 new.', $tester->getDisplay());
    }

    public function testAnUnknownTracker(): void
    {
        $this->expectException(UnsupportedTrackerException::class);

        $this->tester([])->execute(['--tracker' => 'kitsu']);
    }

    public function testItRunsAtNightOnTheSharedWorker(): void
    {
        $tasks = new \ReflectionClass(MangaListRefreshCommand::class)->getAttributes(AsCronTask::class);

        $this->assertCount(1, $tasks);
        $task = $tasks[0]->newInstance();
        $this->assertSame(['@midnight', ['--tracker' => 'main'], 'core_async'], [$task->expression, $task->arguments, $task->transports]);
    }

    /**
     * @return list<ListManga> the entries as they are saved
     */
    private function refresh(string $name, AnimeTrackerInterface $tracker): array
    {
        $tester = $this->tester([$name => $tracker]);
        $tester->execute(['--tracker' => $name]);

        $tester->assertCommandIsSuccessful();

        return $this->saved;
    }

    /**
     * @param array<string, AnimeTrackerInterface> $trackers
     */
    private function tester(array $trackers): CommandTester
    {
        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('mainTracker')->willReturn('anilist');
        $locator = new AnimeTrackerLocator(new ServiceLocator(array_map(static fn (AnimeTrackerInterface $tracker): \Closure => static fn (): AnimeTrackerInterface => $tracker, $trackers)));

        return new CommandTester(new MangaListRefreshCommand($locator, $settings, $this->createConfiguredStub(ListLinker::class, ['link' => ['linked' => 40, 'added' => 2]])));
    }
}
