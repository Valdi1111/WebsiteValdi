<?php

namespace App\MangaBundle\Service\Release;

use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Reads the released volumes of the series that have volumes and are matched with one of MangaBaka, one after the other,
 * and tells its progress (ReleaseCheckProgress).
 *
 * @phpstan-import-type Check from ReleaseCheckProgress
 */
class ReleaseChecker
{
    public function __construct(
        private readonly SeriesRepository       $seriesRepository,
        private readonly MangaBakaClient        $client,
        private readonly ReleaseCheckProgress   $progress,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface         $clock,
    ) {
    }

    /**
     * An error on one series keeps what it had and does not stop the others. When MangaBaka cannot be reached, or asks
     * to wait longer, the check fails.
     *
     * @return Check
     */
    public function check(): array
    {
        $now = $this->clock->now();
        $ids = $this->seriesRepository->findIdsWithVolumes();
        $check = $this->progress->save(['total' => count($ids)] + $this->progress->start());

        foreach ($ids as $id) {
            // Read again: it takes minutes, and an admin may change a series meanwhile
            $this->entityManager->clear();
            $series = $this->seriesRepository->find($id);
            if ($series !== null) {
                $item = ['id' => $id, 'library_id' => $series->getLibraryId(), 'title' => $series->getTitle()];
                try {
                    if (!$this->update($series, $now)) {
                        $check['unlinked'][] = $item;
                    }
                    $this->entityManager->flush();
                } catch (HttpClientException|\UnexpectedValueException $e) {
                    if ($e instanceof TransportExceptionInterface || ($e instanceof HttpExceptionInterface && $e->getResponse()->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS)) {
                        return $this->progress->save(['status' => 'failed', 'error' => 'MangaBaka cannot be reached: try again later.'] + $check);
                    }
                    $check['errors'][] = $item;
                }
            }
            ++$check['processed'];
            $this->progress->save($check);
        }

        return $this->progress->save(['status' => 'completed'] + $check);
    }

    /**
     * @return bool false when the series is not matched with one of MangaBaka
     *
     * @throws HttpClientException       when MangaBaka does not answer
     * @throws \UnexpectedValueException when its answer cannot be used
     */
    private function update(Series $series, \DateTimeImmutable $now): bool
    {
        $id = $series->getMangabakaId();
        if ($id === null) {
            return false;
        }

        $volumes = $this->client->getVolumes($id);
        if ($volumes === [] && $series->getReleases()) {
            // Its data changed in a way the client does not see: a series does not lose every volume
            throw new \UnexpectedValueException('MangaBaka has no volume any more.');
        }
        $series->setReleases($id, $volumes, $now);

        return true;
    }
}
