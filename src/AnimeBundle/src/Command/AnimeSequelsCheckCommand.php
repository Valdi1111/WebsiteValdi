<?php

namespace App\AnimeBundle\Command;

use App\AnimeBundle\Exception\TrackerApiException;
use App\AnimeBundle\Model\Tracker\TrackerAnimeEntry;
use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Reads the sequels of the anime that the user completed or is watching, on the main tracker, for the Dashboard: a part of
 * the list every night, because a tracker gives the relations of one anime at a time.
 */
#[AsCronTask('0 1 * * *', transports: 'library_async')]
#[AsCommand(name: 'anime:sequels:check', description: 'Read the sequels of the anime completed or being watched on the main tracker')]
class AnimeSequelsCheckCommand extends Command
{
    /** So many errors one after the other are of the tracker, not of the anime */
    private const int MAX_ERRORS = 3;

    public function __construct(
        private readonly AnimeTrackerLocator        $trackers,
        private readonly AnimeSettings              $settings,
        private readonly ListAnimeSequelsRepository $sequels,
        private readonly ClockInterface             $clock,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('How many anime to read: first the ones never read, then the ones read longest ago')]
        int $limit = 160,
    ): int {
        $tracker = $this->settings->mainTracker();
        $service = $this->trackers->get($tracker);
        $ids = $this->sequels->findNextToRead($tracker, $limit);
        $read = 0;
        $errors = 0;
        $errorsInARow = 0;

        foreach ($ids as $index => $id) {
            if ($index > 0) {
                // AniList allows 30 requests a minute; MyAnimeList does not say how many
                $this->clock->sleep($tracker === AniListTracker::TRACKER_NAME ? 2 : 1);
            }
            try {
                $entry = $service->fetchAnimeEntry($id);
            } catch (TrackerApiException $e) {
                $io->text($e->getMessage());
                ++$errors;
                if ($e->getPrevious() instanceof TransportExceptionInterface || ++$errorsInARow === self::MAX_ERRORS) {
                    $io->error(sprintf('Stopped: %d of %d anime read on %s, %d error(s).', $read, count($ids), $tracker, $errors));

                    return Command::FAILURE;
                }
                // Not the first one again at the next run
                $this->sequels->save($tracker, $id, null, $this->clock->now());
                continue;
            }
            $sequels = array_filter($entry->getRelations(), static fn(array $relation): bool => $relation['type'] === TrackerAnimeEntry::RELATION_SEQUEL);
            $this->sequels->save($tracker, $id, array_values(array_map(static fn(array $relation): array => $relation['node']->toArray(), $sequels)), $this->clock->now());
            ++$read;
            $errorsInARow = 0;
        }
        $io->success(sprintf('%d of %d anime read on %s, %d error(s).', $read, count($ids), $tracker, $errors));

        return Command::SUCCESS;
    }
}
