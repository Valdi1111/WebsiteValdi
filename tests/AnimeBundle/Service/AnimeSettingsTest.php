<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AutomaticDownloadFilter;
use PHPUnit\Framework\TestCase;

/**
 * The choices of the anime admins, and which anime they let the site download automatically.
 */
class AnimeSettingsTest extends TestCase
{
    public function testWithoutSavedSettingsTheDefaultsApply(): void
    {
        $settings = $this->settings(new SavedAnimeSettings());

        self::assertSame('myanimelist', $settings->mainTracker());
        self::assertSame('animeworld', $settings->mainProvider());
        self::assertSame('env-mal', $settings->trackerUser('myanimelist'));
        self::assertNull($settings->trackerUser('anilist'), 'An empty variable is no user name.');
        foreach (['myanimelist', 'anilist'] as $tracker) {
            self::assertSame([ListAnimeStatus::watching, ListAnimeStatus::plan_to_watch], $settings->downloadStatuses($tracker));
        }
    }

    public function testTheSavedSettingsWin(): void
    {
        $settings = $this->settings(new SavedAnimeSettings()
            ->setMainTracker('anilist')
            ->setMainProvider('animeunity')
            ->setTrackerUsers(['anilist' => 'saved'])
            ->setDownloadStatuses(['anilist' => ['on_hold'], 'myanimelist' => []]));

        self::assertSame('anilist', $settings->mainTracker());
        self::assertSame('animeunity', $settings->mainProvider());
        self::assertSame('saved', $settings->trackerUser('anilist'));
        self::assertSame('env-mal', $settings->trackerUser('myanimelist'));
        self::assertNull($settings->savedTrackerUser('myanimelist'));
        self::assertSame([ListAnimeStatus::on_hold], $settings->downloadStatuses('anilist'));
        self::assertSame([], $settings->downloadStatuses('myanimelist'));
    }

    public function testTheListOfTheMainTrackerDecidesTheAutomaticDownloads(): void
    {
        // Watched on MyAnimeList, on hold on AniList
        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findOneBy')->willReturnCallback(static fn(array $criteria): ?ListAnime => match ($criteria) {
            ['id' => 1, 'tracker' => 'myanimelist'] => new ListAnime()->setStatus(ListAnimeStatus::watching),
            ['id' => 2, 'tracker' => 'anilist'] => new ListAnime()->setStatus(ListAnimeStatus::on_hold),
            default => null,
        });
        $episode = new ScrapedEpisode()->setTrackers([TrackerIdentifier::fromMyAnimeList(1), TrackerIdentifier::fromAniList(2)]);
        $saved = new SavedAnimeSettings();
        $filter = new AutomaticDownloadFilter($this->settings($saved), $list);

        $filter->check($episode);
        self::assertRefused('is not in the list of the main tracker (myanimelist)', $filter, new ScrapedEpisode()->setTrackers([TrackerIdentifier::fromAniList(2)]));

        $saved->setMainTracker('anilist');
        self::assertRefused('has the status "on_hold" in the list of the main tracker (anilist)', $filter, $episode);

        $saved->setDownloadStatuses(['anilist' => ['on_hold']]);
        $filter->check($episode);

        // No status: nothing is downloaded automatically
        $saved->setDownloadStatuses(['anilist' => []]);
        self::assertRefused('has the status "on_hold"', $filter, $episode);
        self::assertRefused('is not in the list', $filter, new ScrapedEpisode()->setTrackers([TrackerIdentifier::fromMyAnimeList(1)]));
    }

    private static function assertRefused(string $message, AutomaticDownloadFilter $filter, ScrapedEpisode $episode): void
    {
        try {
            $filter->check($episode);
        } catch (AutomaticDownloadRefusedException $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }
        self::fail('The download should be refused.');
    }

    private function settings(SavedAnimeSettings $saved): AnimeSettings
    {
        $repository = $this->createStub(SavedAnimeSettingsRepository::class);
        $repository->method('get')->willReturn($saved);

        return new AnimeSettings('env-mal', '', $repository);
    }
}
