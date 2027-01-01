<?php

namespace App\GamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Repository\TimelineEntryRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Stores what the readers find. A reader that fails leaves the entries of its game as they are, and does not stop the
 * others.
 *
 * An entry that its source no longer lists stays when it has started, because the games remove a notice before the end
 * of its event; it is removed when it has not, because it was moved or cancelled.
 */
class TimelineUpdater
{
    /**
     * @param iterable<TimelineReaderInterface> $readers
     */
    public function __construct(
        #[AutowireIterator(TimelineReaderInterface::TAG)]
        private readonly iterable $readers,
        private readonly TimelineEntryRepository $repository,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param ?string $provider only the readers of this provider
     *
     * @return array<string, int> items read by game
     *
     * @throws \RuntimeException after every reader has run, when at least one failed
     */
    public function update(?string $provider = null): array
    {
        $counts = [];
        $errors = [];
        foreach ($this->readers as $reader) {
            if ($provider !== null && $reader->getProvider() !== $provider) {
                continue;
            }

            $game = $reader->getGame();
            try {
                $items = $reader->read();
                // No source is ever without one of its kinds: the site or the format changed
                foreach ($reader->getKinds() as $kind) {
                    if (!in_array($kind, array_column($items, 'kind'), true)) {
                        throw new \RuntimeException(sprintf('The source has no usable %s.', $kind->value));
                    }
                }
            } catch (\Exception $e) {
                $this->logger->error('Timeline not updated, previous entries kept', ['game' => $game, 'reader' => $reader::class, 'error' => $e->getMessage()]);
                $errors[] = sprintf('%s: %s', $game, $e->getMessage());
                continue;
            }

            $this->store($reader, $items);
            $counts[$game] = ($counts[$game] ?? 0) + count($items);
        }

        if ($errors !== []) {
            throw new \RuntimeException('Timeline not updated for ' . implode('; ', $errors));
        }

        return $counts;
    }

    /**
     * @param list<TimelineItem> $items
     */
    private function store(TimelineReaderInterface $reader, array $items): void
    {
        $now = $this->clock->now();
        $entries = [];
        foreach ($this->repository->findOfGame($reader->getGame(), $reader->getKinds()) as $entry) {
            $entries[$entry->getKind()->value][$entry->getSourceKey()][$entry->getRegion()] = $entry;
        }

        $added = [];
        foreach ($items as $item) {
            $entry = $entries[$item->kind->value][$item->key][$item->region] ?? null;
            unset($entries[$item->kind->value][$item->key][$item->region]);
            if ($entry !== null) {
                $entry->update($item);
            } elseif (!$item->end->isPast($now)) {
                $added[] = new TimelineEntry($reader->getGame(), $item);
            }
        }

        $removed = [];
        array_walk_recursive($entries, static function (TimelineEntry $entry) use ($now, &$removed): void {
            if (!$entry->getStart()->isPast($now)) {
                $removed[] = $entry;
            }
        });

        $this->repository->save($added, $removed);
    }
}
