<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Repository\PartRepository;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Makes the covers of the volumes and the chapters that are not there yet, of every library: after a scan, and after a
 * refresh that read the first pages again.
 *
 * The core_async worker has other tasks: a run stops after a minute, and queues the next one.
 *
 * @phpstan-import-type Covers from CoverProgress
 */
class CoverWarmup
{
    private const int MAX_SECONDS = 60;

    public function __construct(
        private readonly PartRepository      $partRepository,
        private readonly CacheManager        $cacheManager,
        private readonly FilterService       $filterService,
        private readonly CoverProgress       $progress,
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
        // The ones that cannot be made are tried once
        $missing = array_diff_key($this->findMissing(), array_flip(array_column($run['errors'], 'id')));
        // Some were made by a page, or are new, since the last run
        $run = $this->progress->save(['total' => $run['processed'] + count($missing)] + $run);

        foreach ($missing as $id => $filters) {
            if ($this->clock->now() >= $end) {
                $this->queue();

                return $this->progress->save(['status' => 'queued'] + $run);
            }
            try {
                foreach ($filters as $filter) {
                    $this->filterService->warmUpCache((string) $id, $filter);
                }
            } catch (\Exception $e) {
                $part = $this->partRepository->find($id);
                $run['errors'][] = ['id' => $id, 'series' => $part?->getSeries()->getTitle() ?? '', 'part' => $part?->getPath(), 'error' => $e->getMessage()];
            }
            ++$run['processed'];
            $this->progress->save($run);
        }

        return $this->progress->save(['status' => 'completed'] + $run);
    }

    /**
     * @return array<int, list<string>> the filters of the images that are not there, by the id of the part
     */
    private function findMissing(): array
    {
        $missing = [];
        foreach ($this->partRepository->findWithCover() as $id => $first) {
            // The page of a series shows the cover of its first part larger
            $filters = array_filter(
                $first ? CoverUrlGenerator::FILTERS : [CoverUrlGenerator::FILTER_THUMB],
                fn (string $filter): bool => !$this->cacheManager->isStored((string) $id, $filter),
            );
            if ($filters !== []) {
                $missing[$id] = array_values($filters);
            }
        }

        return $missing;
    }

    private function queue(): void
    {
        $this->bus->dispatch(new RunCommandMessage('manga:covers:warmup', throwOnFailure: false), [new TransportNamesStamp('core_async')]);
    }
}
