<?php

namespace App\GamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Repository\TimelineEntryRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Stores what the readers find. A reader that fails leaves the entries of its game as they are, and does not stop the
 * others. One that finds only a part of its kinds (events, banners) leaves the entries of the others: a game can be
 * without a banner for some days.
 *
 * An entry that its source no longer lists stays when it has started, because the games remove a notice before the end
 * of its event; it is removed when it has not, because it was moved or cancelled, unless the source has no next entry at
 * all.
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
                // No source is ever empty: the site or the format changed
                if ($items === []) {
                    throw new \RuntimeException('The source has no usable entry.');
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
        $found = array_column($items, 'kind');
        $kinds = array_values(array_filter($reader->getKinds(), static fn (TimelineKind $kind): bool => in_array($kind, $found, true)));
        foreach (array_udiff($reader->getKinds(), $kinds, static fn (TimelineKind $a, TimelineKind $b): int => $a->value <=> $b->value) as $missing) {
            $this->logger->warning('The source has no entry of a kind, the previous ones are kept', ['game' => $reader->getGame(), 'reader' => $reader::class, 'kind' => $missing->value]);
        }

        $entries = [];
        foreach ($this->repository->findOfGame($reader->getGame(), $kinds) as $entry) {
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

        // Without any next item, the source has withdrawn the notice that listed them, and not cancelled them all
        $withNext = array_map(static fn (TimelineItem $item): string => $item->kind->value, array_filter($items, static fn (TimelineItem $item): bool => !$item->start->isPast($now)));
        $removed = [];
        foreach ($entries as $kind => $vanished) {
            array_walk_recursive($vanished, static function (TimelineEntry $entry) use ($now, $kind, $withNext, &$removed): void {
                if (in_array($kind, $withNext, true) && !$entry->getStart()->isPast($now)) {
                    $removed[] = $entry;
                }
            });
        }

        $this->repository->save($added, $removed);
    }
}
