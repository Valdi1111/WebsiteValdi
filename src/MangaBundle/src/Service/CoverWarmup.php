<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\Live\LivePublisher;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Makes the covers of the volumes and the chapters that are not there yet, of every library: after a scan, and after
 * anything else that reads files again. The pages show no first page before it, and are told when it is there.
 *
 * The operations_async worker has other tasks: a run stops after a minute, and queues the next one.
 *
 * @phpstan-import-type Covers from CoverProgress
 */
class CoverWarmup
{
    private const int MAX_SECONDS = 60;
    /** Seconds between two updates for the pages, which then load their list again */
    private const int TELL_AFTER = 3;

    public function __construct(
        private readonly PartRepository      $partRepository,
        private readonly CacheManager        $cacheManager,
        private readonly FilterService       $filterService,
        private readonly CoverProgress       $progress,
        private readonly LivePublisher       $live,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface      $clock,
    ) {
    }

    /**
     * Queues it when a cover is missing. The one that waits or runs looks for them again by itself.
     */
    public function start(): void
    {
        if (!$this->progress->isActive() && ($missing = $this->findMissing()) !== []) {
            $this->progress->save(['total' => count($missing)] + $this->progress->queue());
            $this->queue();
        }
    }

    /**
     * @return Covers its state
     */
    public function run(): array
    {
        $end = $this->clock->now()->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $run = $this->progress->start();
        $missing = $this->findUntried($run);
        // Some were made by a page, or are new, since the last run
        $run = $this->progress->save(['total' => $run['processed'] + count($missing)] + $run);

        $made = [];
        $told = $this->clock->now();
        foreach ($missing as $id => ['series' => $series, 'filters' => $filters]) {
            $now = $this->clock->now();
            if ($made !== [] && ($now >= $end || $now >= $told->modify(sprintf('+%d seconds', self::TELL_AFTER)))) {
                $this->live->covers(array_keys($made));
                $made = [];
                // After it: a hub that hangs takes seconds
                $told = $this->clock->now();
            }
            if ($now >= $end) {
                $this->queue();

                return $this->progress->save(['status' => 'queued'] + $run);
            }
            try {
                foreach ($filters as $filter) {
                    $this->filterService->warmUpCache((string) $id, $filter);
                }
                $made[$series] = true;
            } catch (\Exception $e) {
                $part = $this->partRepository->find($id);
                if ($part === null) {
                    // Deleted meanwhile
                    --$run['total'];
                    continue;
                }
                $run['errors'][] = ['id' => $id, 'series' => $part->getSeries()->getTitle(), 'part' => $part->getPath(), 'error' => $e->getMessage()];
            }
            ++$run['processed'];
            $this->progress->save($run);
        }
        if ($made !== []) {
            $this->live->covers(array_keys($made));
        }
        // What an admin did meanwhile, whose start() left it to this run
        if ($this->findUntried($run) !== []) {
            $this->queue();

            return $this->progress->save(['status' => 'queued'] + $run);
        }

        return $this->progress->save(['status' => 'completed'] + $run);
    }

    /**
     * @param Covers $run
     *
     * @return array<int, array{series: int, filters: list<string>}> without the ones that cannot be made, which are tried once
     */
    private function findUntried(array $run): array
    {
        return array_diff_key($this->findMissing(), array_flip(array_column($run['errors'], 'id')));
    }

    /**
     * @return array<int, array{series: int, filters: list<string>}> the filters of the images that are not there, by the id
     *                                                              of the part
     */
    private function findMissing(): array
    {
        $missing = [];
        foreach ($this->partRepository->findWithCover() as $id => ['series' => $series, 'first' => $first]) {
            // The page of a series shows the cover of its first part larger
            $filters = array_filter(
                $first ? CoverUrlGenerator::FILTERS : [CoverUrlGenerator::FILTER_THUMB],
                fn (string $filter): bool => !$this->cacheManager->isStored((string) $id, $filter),
            );
            if ($filters !== []) {
                $missing[$id] = ['series' => $series, 'filters' => array_values($filters)];
            }
        }

        return $missing;
    }

    private function queue(): void
    {
        $this->bus->dispatch(new RunCommandMessage('manga:covers:warmup', throwOnFailure: false), [new TransportNamesStamp('operations_async')]);
    }
}
