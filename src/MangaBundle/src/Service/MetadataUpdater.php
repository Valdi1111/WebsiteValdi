<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataVolume;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Brings the metadata of a series and of its volumes in line with MangaBaka, and sets or removes its match.
 *
 * MangaBaka is read before anything changes, so after an error the series is as it was. It takes seconds: the rows are
 * then read again, and an edit that an admin saved meanwhile counts, with its locks. A locked field stays, unless the
 * admin asked to replace the locked ones too: they are then unlocked.
 */
class MetadataUpdater
{
    public function __construct(
        private readonly MangaBakaClient          $client,
        private readonly PartRepository           $partRepository,
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartMetadataRepository   $partMetadataRepository,
        private readonly CoverManager             $coverManager,
        private readonly CoverStore               $coverStore,
        private readonly EntityManagerInterface   $entityManager,
        private readonly ClockInterface           $clock,
    ) {
    }

    /**
     * Reads a series and its volumes, and matches it with this series of MangaBaka if it is not already. What came from
     * another match goes first. Nothing changes when an admin gave the series another match meanwhile, or removed it.
     *
     * @param bool $manual the match is the choice of an admin
     *
     * @return bool false when only the cover could not be downloaded or stored
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     * @throws MetadataException         when MangaBaka does not have the series
     * @throws MangaException            when an admin matches a series that was deleted meanwhile
     */
    public function update(Series $series, int $mangabakaId, bool $replaceLocked = false, bool $manual = false): bool
    {
        $data = $this->client->getSeries($mangabakaId) ?? throw MetadataException::invalid('MangaBaka does not have this series.');
        $volumes = $this->readVolumes($data->id, $this->partRepository->findBySeries($series));
        $cover = null;
        $isCoverRead = true;
        if ($data->cover !== null && ($replaceLocked || !$this->seriesMetadataRepository->find($series->getId())?->isLocked('cover'))) {
            try {
                $cover = $this->coverManager->download($series, $data->cover);
            } catch (HttpClientException|MetadataException) {
                $isCoverRead = false;
            }
        }

        // From here on nothing waits
        if (!$this->seriesMetadataRepository->reload($series)) {
            return $manual ? throw MangaException::notFound('Series not found.') : true;
        }
        $old = $series->getMangabakaId();
        // The old id of a series that was merged into another one on MangaBaka is still the same series
        $sameMatch = in_array($old, [$mangabakaId, $data->id], true);
        if (!$manual && !$sameMatch && ($old !== null || $this->seriesMetadataRepository->find($series->getId())?->isMatchManual())) {
            return true;
        }
        if ($sameMatch && $this->hasLostVolumes($series, $volumes)) {
            $volumes = null;
        }
        $parts = $this->partRepository->findBySeries($series);

        if ($old !== null && !$sameMatch) {
            $this->drop($series);
        }
        $now = $this->clock->now();
        $metadata = $this->seriesMetadataRepository->findOrNew($series);
        if ($replaceLocked) {
            $metadata->setLockedFields([]);
        }
        // A title an admin chose before there were locks is neither the one of the folder nor the one of MangaBaka
        if ($replaceLocked || (!$metadata->isLocked('title') && in_array($series->getTitle(), [$series->getPath(), $metadata->getProviderTitle()], true))) {
            $series->setTitle($data->title);
        }
        $metadata->fill($data, $now)->setMatch($manual || $metadata->isMatchManual(), $now);
        $series->setMangabakaId($data->id);
        $this->setVolumes($series, $parts, $volumes, $replaceLocked);

        try {
            $this->coverManager->follow($metadata, $cover);
        } catch (IOException) {
            return false;
        }

        return $isCoverRead;
    }

    /**
     * Reads the volumes among some parts of a series. Without a match, only a locked cover can change. Nothing changes
     * when the match does meanwhile.
     *
     * @param list<Part> $parts
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function updateParts(Series $series, array $parts, bool $replaceLocked = false): void
    {
        $id = $series->getMangabakaId();
        $volumes = $id === null ? null : $this->readVolumes($id, $parts);

        if (!$this->seriesMetadataRepository->reload($series) || $series->getMangabakaId() !== $id) {
            return;
        }
        // The ones that were not deleted
        $parts = array_values(array_filter($this->partRepository->findBySeries($series), static fn (Part $part): bool => in_array($part, $parts, true)));
        $this->setVolumes($series, $parts, $this->hasLostVolumes($series, $volumes) ? null : $volumes, $replaceLocked);
    }

    /**
     * Removes the match, which the automatic one does not set again.
     */
    public function unmatch(Series $series): void
    {
        $this->seriesMetadataRepository->findOrNew($series)->setMatch(true, $this->clock->now());
        $this->drop($series);
    }

    /**
     * Removes what came from MangaBaka: the locked fields stay, but for the covers, which are of the wrong series.
     */
    private function drop(Series $series): void
    {
        $metadata = $this->seriesMetadataRepository->findOrNew($series);
        if (!$metadata->isLocked('title') && $series->getTitle() === $metadata->getProviderTitle()) {
            $series->setTitle($series->getPath());
        }
        $series->setMangabakaId(null);
        $folders = [];
        foreach ([$metadata, ...$this->partMetadataRepository->findBySeries($series)] as $row) {
            if ($row->getCoverSource() === CoverSource::Provider) {
                $row->setCover(CoverSource::Page)->unlock('cover');
                $folders[] = $row->getCoverFolder();
            }
            $row->fill(null);
            if ($row instanceof PartMetadata && $row->isEmpty()) {
                $this->entityManager->remove($row);
            }
        }
        $this->entityManager->flush();
        array_walk($folders, fn (string $folder) => $this->coverStore->clean($folder));
    }

    /**
     * @param list<Part> $parts
     *
     * @return list<MetadataVolume>|null null when there is no volume to look for
     */
    private function readVolumes(int $mangabakaId, array $parts): ?array
    {
        return array_any($parts, self::isVolume(...)) ? $this->client->getWorks($mangabakaId) : null;
    }

    /**
     * Its data changed in a way the client does not see: a series does not lose every volume (see ReleaseChecker).
     *
     * @param list<MetadataVolume>|null $volumes
     */
    private function hasLostVolumes(Series $series, ?array $volumes): bool
    {
        return $volumes === [] && $series->getReleases();
    }

    /**
     * Gives each volume what MangaBaka says of its number, and saves everything. MangaBaka has nothing on the chapters:
     * one that was taken for a volume before loses what came from there. The automatic cover of both is the first page.
     *
     * @param list<Part>                $parts
     * @param list<MetadataVolume>|null $volumes null keeps what the volumes have
     */
    private function setVolumes(Series $series, array $parts, ?array $volumes, bool $replaceLocked): void
    {
        $now = $this->clock->now();
        if ($volumes !== null) {
            // The same answer as the one of the check for new volumes
            $series->setReleases($series->getMangabakaId(), MangaBakaClient::releases($volumes), $now);
        }
        $byNumber = [];
        foreach ($volumes ?? [] as $volume) {
            $byNumber[(string) $volume->number] = $volume;
        }

        $rows = $this->partMetadataRepository->findByParts(array_map(static fn (Part $part): int => (int) $part->getId(), $parts));
        $folders = [];
        foreach ($parts as $part) {
            $isVolume = self::isVolume($part);
            $volume = $isVolume ? $byNumber[(string) $part->getNumber()] ?? null : null;
            $row = $rows[$part->getId()] ?? null;
            if ($row === null) {
                if ($volume === null) {
                    continue;
                }
                $this->entityManager->persist($row = new PartMetadata($part));
            }
            if ($replaceLocked) {
                $row->setCover(CoverSource::Page)->unlock('cover');
                $folders[] = $row->getCoverFolder();
            }
            if (!$isVolume || $volumes !== null) {
                if ($replaceLocked && $isVolume) {
                    $row->setLockedFields([]);
                }
                $row->fill($volume, $volume === null ? null : $now);
            }
            if ($row->isEmpty()) {
                $this->entityManager->remove($row);
            }
        }
        $this->entityManager->flush();
        array_walk($folders, fn (string $folder) => $this->coverStore->clean($folder));
    }

    private static function isVolume(Part $part): bool
    {
        return $part->getKind() === PartKind::Volume && $part->getNumber() !== null;
    }
}
