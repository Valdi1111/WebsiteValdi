<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\CoreBundle\Service\Metadata\MetadataMatcher;
use App\MangaBundle\Command\MetadataRefreshCommand;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Does the refresh of the metadata that is queued for a library (MetadataRefreshStarter), one series after the other. A
 * series without a match is looked for first, unless an admin removed its match.
 *
 * The operations_async worker has other tasks: a run stops after a minute, and queues the next one.
 *
 * @phpstan-import-type Refresh from MetadataRefreshProgress
 * @phpstan-import-type Work from MetadataRefreshProgress
 */
class MetadataRefresher
{
    private const int MAX_SECONDS = 60;

    public function __construct(
        private readonly MetadataRefreshProgress  $progress,
        private readonly SeriesRepository         $seriesRepository,
        private readonly PartRepository           $partRepository,
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly MetadataMatcher          $matcher,
        private readonly MetadataUpdater          $updater,
        private readonly PartMetadataRefresher    $partRefresher,
        private readonly CoverWarmup              $covers,
        private readonly EntityManagerInterface   $entityManager,
        private readonly MessageBusInterface      $bus,
        private readonly ClockInterface           $clock,
    ) {
    }

    /**
     * It clears the entity manager: the library given is no longer managed after it.
     *
     * An error on one series keeps what it had and does not stop the others. When MangaBaka cannot be reached, or asks
     * to wait longer, the refresh fails.
     *
     * @return Refresh|null its state, null when nothing was queued
     */
    public function run(Library $library): ?array
    {
        $progress = $this->progress->of($library);
        $libraryId = (int) $library->getId();
        $end = $this->clock->now()->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $run = $progress->change(static fn (?array $run): ?array => in_array($run['status'] ?? null, ['queued', 'running'], true) ? ['status' => 'running'] + $run : null);

        while ($run !== null && $run['work'] !== []) {
            if ($this->clock->now() >= $end) {
                MetadataRefreshCommand::queue($this->bus, $libraryId);

                return $progress->change(static fn (?array $run): ?array => $run === null ? null : ['status' => 'queued'] + $run);
            }
            // Read again: it takes minutes, and an admin may change a series meanwhile
            $this->entityManager->clear();
            $item = $run['work'][0];
            try {
                $result = $this->process($libraryId, $item);
            } catch (HttpClientException) {
                // The files of some parts may have been read again before it
                $this->covers->start();

                return $progress->change(static fn (?array $run): ?array => $run === null ? null : [
                    'status' => 'failed',
                    'error' => 'MangaBaka cannot be reached: try again later.',
                    'work' => [],
                ] + $run);
            }
            $isLastWithParts = $item['parts'] !== [] && !array_any(array_slice($run['work'], 1), static fn (array $left): bool => $left['parts'] !== []);
            $run = $progress->change(static function (?array $run) use ($item, $result): ?array {
                if ($run === null) {
                    return null;
                }
                $work = array_slice($run['work'], 1);

                return [
                    'status' => $work === [] ? 'completed' : 'running',
                    'processed' => $run['processed'] + MetadataRefreshStarter::count($item),
                    'errors' => [...$run['errors'], ...$result['errors']],
                    'unmatched' => [...$run['unmatched'], ...$result['unmatched']],
                    'work' => $work,
                ] + $run;
            });
            if ($isLastWithParts) {
                // Their first pages were read again, and a thumbnail has no address until CoverWarmup makes it
                $this->covers->start();
            }
        }

        return $run;
    }

    /**
     * @param Work $item
     *
     * @return array{errors: list<array{series: string, part: ?string, error: string}>, unmatched: list<array{id: int, title: string}>}
     *
     * @throws HttpClientException when MangaBaka cannot be reached
     */
    private function process(int $libraryId, array $item): array
    {
        $result = ['errors' => [], 'unmatched' => []];
        $series = $this->seriesRepository->find($item['series']);
        if ($series === null || $series->getLibraryId() !== $libraryId) {
            // Deleted, or moved to another library, since it was queued
            return $result;
        }
        $title = $series->getTitle();
        $error = static fn (?string $part, string $error): array => ['series' => $title, 'part' => $part, 'error' => $error];

        try {
            if ($item['parts'] !== []) {
                $parts = $this->partRepository->findBy(['series' => $series, 'id' => $item['parts']]);
                foreach ($this->partRefresher->refresh($series, $parts, $item['replace_locked']) as $path => $message) {
                    $result['errors'][] = $error((string) $path, $message);
                }
            } else {
                $isManual = $this->seriesMetadataRepository->find($item['series'])?->isMatchManual() ?? false;
                $id = $series->getMangabakaId() ?? ($isManual ? null : $this->matcher->find([$series->getTitle(), $series->getPath()], $series->getLibrary()->getContent()->accepts(...)));
                if ($id === null) {
                    // An admin can match it, or delete it, during the search
                    if ($this->seriesMetadataRepository->reload($series) && $series->getMangabakaId() === null) {
                        $metadata = $this->seriesMetadataRepository->findOrNew($series);
                        $metadata->setMatch($metadata->isMatchManual(), $this->clock->now());
                        $this->entityManager->flush();
                        $result['unmatched'][] = ['id' => $item['series'], 'title' => $title];
                    }
                } elseif (!$this->updater->update($series, $id, $item['replace_locked'])) {
                    $result['errors'][] = $error(null, 'The cover cannot be downloaded or stored.');
                }
            }
        } catch (HttpClientException|\UnexpectedValueException $e) {
            if (MangaBakaClient::isOutOfReach($e)) {
                throw $e;
            }
            $result['errors'][] = $error(null, 'MangaBaka answered with an error.');
        } catch (MetadataException $e) {
            $result['errors'][] = $error(null, $e->getMessage());
        }

        return $result;
    }
}
