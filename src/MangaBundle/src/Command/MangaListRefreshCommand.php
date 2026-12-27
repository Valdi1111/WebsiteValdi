<?php

namespace App\MangaBundle\Command;

use App\AnimeBundle\Command\AnimeCacheRefreshCommand;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Model\AlListManga;
use App\MangaBundle\Model\MalListManga;
use App\MangaBundle\Service\ListLinker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Reads the manga list of the user again from the trackers, whose clients and user names are the ones of AnimeBundle:
 * every night the list of the main tracker, and one list with "Sync" in the site. The Settings page of the anime runs it
 * by its name when a user name or the main tracker changes. Then the new entries are linked to what the user owns.
 */
#[AsCronTask('@midnight', arguments: ['--tracker' => AnimeCacheRefreshCommand::MAIN_TRACKER], transports: 'core_async')]
#[AsCommand(name: 'manga:list:refresh', description: 'Read the manga lists of the trackers again')]
class MangaListRefreshCommand extends Command
{
    /** An entry of the list as each tracker answers it */
    private const array MODELS = [
        MyAnimeListTracker::TRACKER_NAME => MalListManga::class,
        AniListTracker::TRACKER_NAME => AlListManga::class,
    ];
    private const array FIELDS = ['id', 'title', 'alternative_titles', 'nsfw', 'media_type', 'num_volumes', 'num_chapters', 'list_status'];

    public function __construct(
        private readonly AnimeTrackerLocator $trackerLocator,
        private readonly AnimeSettings       $settings,
        private readonly ListLinker          $linker,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('myanimelist, anilist, main for the main tracker of the anime Settings page, or all')]
        string $tracker = 'all',
    ): int {
        $trackers = match ($tracker) {
            'all' => array_keys(self::MODELS),
            AnimeCacheRefreshCommand::MAIN_TRACKER => [$this->settings->mainTracker()],
            default => [$tracker],
        };
        foreach ($trackers as $name) {
            $list = $this->trackerLocator->get($name)->refreshCache('manga', self::MODELS[$name], ListManga::class, self::FIELDS);
            $io->success(sprintf('%d entries read from %s.', count($list), $name));
        }
        $io->text(sprintf('%d entries linked to a series or a shelf, %d new.', ...array_values($this->linker->link())));

        return Command::SUCCESS;
    }
}
