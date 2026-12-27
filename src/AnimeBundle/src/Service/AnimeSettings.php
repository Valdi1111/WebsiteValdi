<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The choices of the anime admins (Settings page): the main tracker and provider, the user name on each tracker and the
 * list statuses whose episodes are downloaded automatically. {@see SavedAnimeSettings} has the default values.
 */
class AnimeSettings
{
    private const array DEFAULT_DOWNLOAD_STATUSES = [ListAnimeStatus::watching, ListAnimeStatus::plan_to_watch];

    public function __construct(
        #[Autowire(param: 'anime.myanimelist.user')]
        private readonly ?string $myAnimeListUser,
        #[Autowire(param: 'anime.anilist.user')]
        private readonly ?string $aniListUser,
        private readonly SavedAnimeSettingsRepository $repository,
    ) {
    }

    /** The tracker whose lists are refreshed every night and decide what is downloaded automatically */
    public function mainTracker(): string
    {
        return $this->repository->get()->getMainTracker();
    }

    /** The only provider that automatic downloads come from */
    public function mainProvider(): string
    {
        return $this->repository->get()->getMainProvider();
    }

    /** The user name saved in the Settings page, else the one of .env, else null */
    public function trackerUser(string $tracker): ?string
    {
        return $this->savedTrackerUser($tracker) ?? $this->defaultTrackerUser($tracker);
    }

    /** The user name saved in the Settings page: null when the one of .env applies */
    public function savedTrackerUser(string $tracker): ?string
    {
        return $this->repository->get()->getTrackerUsers()[$tracker] ?? null;
    }

    /** The user name of .env */
    public function defaultTrackerUser(string $tracker): ?string
    {
        return match ($tracker) {
            MyAnimeListTracker::TRACKER_NAME => $this->myAnimeListUser,
            AniListTracker::TRACKER_NAME => $this->aniListUser,
            default => null,
        } ?: null;
    }

    /**
     * @return list<ListAnimeStatus>
     */
    public function downloadStatuses(string $tracker): array
    {
        $saved = $this->repository->get()->getDownloadStatuses()[$tracker] ?? null;

        return $saved === null ? self::DEFAULT_DOWNLOAD_STATUSES : array_map(ListAnimeStatus::from(...), $saved);
    }
}
