<?php

namespace App\AnimeBundle\Service\Tracker;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\Activity\OperationProgress;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The state of the last refresh of the list of a tracker: of() gives the one to read and write, the service itself is of
 * none. `processed` is how many anime the list has, at the end: until then nobody can know it.
 *
 * @phpstan-type Refresh array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, processed: int, error: ?string}
 *
 * @extends OperationProgress<Refresh>
 */
class ListRefreshProgress extends OperationProgress
{
    private const array TRACKER_LABELS = [MyAnimeListTracker::TRACKER_NAME => 'MyAnimeList', AniListTracker::TRACKER_NAME => 'AniList'];

    private string $tracker;

    public function __construct(
        #[Target('anime.operations.cache')]
        CacheItemPoolInterface $cache,
        ?ActivityPublisher     $activity = null,
    ) {
        parent::__construct($cache, $activity);
    }

    public function of(string $tracker): static
    {
        $progress = clone $this;
        $progress->key = "list_refresh.$tracker";
        $progress->tracker = $tracker;

        return $progress;
    }

    protected function blank(): array
    {
        return ['processed' => 0, 'error' => null];
    }

    protected function site(): ActivitySite
    {
        return ActivitySite::Anime;
    }

    protected function title(): string
    {
        return sprintf('Refresh of the %s list', self::TRACKER_LABELS[$this->tracker]);
    }

    protected function link(): string
    {
        return '/list-anime';
    }

    protected function result(array $run): string
    {
        return $run['processed'] . ' anime';
    }
}
