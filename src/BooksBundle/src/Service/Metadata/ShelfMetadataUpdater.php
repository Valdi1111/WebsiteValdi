<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\ShelfCreator;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Brings the metadata of a shelf in line with MangaBaka, and sets or removes its match.
 *
 * MangaBaka is read before anything changes, so after an error the shelf is as it was. The rows are then read again, and
 * an edit that an admin saved meanwhile counts, with its locks. A locked field stays, unless the admin asked to replace
 * the locked ones too: they are then unlocked.
 *
 * The title of the series is the name of the shelf. It is the one of RanobeDB, when the shelf has a series there:
 * MangaBaka splits some series into parts, or gives them the title of their first volume.
 */
class ShelfMetadataUpdater
{
    public function __construct(
        private readonly MangaBakaClient         $client,
        private readonly ShelfMetadataRepository $metadataRepository,
        private readonly ShelfCreator            $shelfCreator,
        private readonly CoverStore              $covers,
        private readonly EntityManagerInterface  $entityManager,
        private readonly ClockInterface          $clock,
    ) {
    }

    /**
     * Reads the series of a shelf, and matches it with this one of MangaBaka if it is not already. What came from another
     * match goes first. Nothing changes when an admin gave the shelf another match meanwhile, or removed it, or gave it
     * another series on RanobeDB: the match may come from the old one.
     *
     * @param ?RanobeDbSeries $series what ShelfMatcher::readSeries() gave
     * @param bool            $manual the match is the choice of an admin
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     * @throws MetadataException         when MangaBaka does not have the series, or an admin matches a shelf that was
     *                                   deleted meanwhile
     */
    public function update(Shelf $shelf, int $mangabakaId, ?RanobeDbSeries $series = null, bool $replaceLocked = false, bool $manual = false): void
    {
        $ranobedbId = $shelf->getRanobedbId();
        $data = $this->client->getSeries($mangabakaId) ?? throw MetadataException::invalid('MangaBaka does not have this series.');

        // From here on nothing waits
        if (!$this->metadataRepository->reload($shelf)) {
            if ($manual) {
                throw MetadataException::notFound('Shelf not found.');
            }

            return;
        }
        $old = $shelf->getMangabakaId();
        // The old id of a series that was merged into another one on MangaBaka is still the same series
        $sameMatch = in_array($old, [$mangabakaId, $data->id], true);
        if (!$manual && !$sameMatch && ($old !== null || $shelf->getRanobedbId() !== $ranobedbId || $this->metadataRepository->find($shelf->getId())?->isMatchManual())) {
            return;
        }

        $metadata = $old === null || $sameMatch ? $this->metadataRepository->findOrNew($shelf) : $this->drop($shelf);
        $now = $this->clock->now();
        if ($replaceLocked) {
            $metadata->setCover(CoverSource::Page)->setLockedFields([]);
        }
        $title = $this->setTitle($shelf, $metadata, $series?->title ?: $data->title, $replaceLocked);
        $metadata->fill($data, $now)->setProviderTitle($title)->setMatch($manual || $metadata->isMatchManual(), $now);
        $shelf->setMangabakaId($data->id);
        $this->save($metadata);
    }

    /**
     * Remembers that a shelf was looked for and not found, and gives it the title it has on RanobeDB. Nothing changes when
     * an admin matched it meanwhile.
     *
     * @param ?RanobeDbSeries $series what ShelfMatcher::readSeries() gave
     *
     * @return bool whether it has no match
     */
    public function leaveUnmatched(Shelf $shelf, ?RanobeDbSeries $series = null, bool $replaceLocked = false): bool
    {
        if (!$this->metadataRepository->reload($shelf) || $shelf->getMangabakaId() !== null) {
            return false;
        }
        $metadata = $this->metadataRepository->findOrNew($shelf);
        if ($series !== null) {
            if ($replaceLocked) {
                $metadata->unlock('title');
            }
            $metadata->setProviderTitle($this->setTitle($shelf, $metadata, $series->title, $replaceLocked));
        }
        $this->save($metadata->setMatch($metadata->isMatchManual(), $this->clock->now()));

        return true;
    }

    /**
     * Removes the match, which the automatic one does not set again. The title of RanobeDB stays.
     *
     * @param ?RanobeDbSeries $series what ShelfMatcher::readSeries() gave
     */
    public function unmatch(Shelf $shelf, ?RanobeDbSeries $series = null): void
    {
        $metadata = $this->drop($shelf);
        if ($series !== null) {
            $metadata->setProviderTitle($this->setTitle($shelf, $metadata, $series->title, false));
        }
        $this->save($metadata->setMatch(true, $this->clock->now()));
    }

    /**
     * For a shelf that gets another series on RanobeDB: an automatic match may come from the old one, so it goes, and is
     * looked for again. It stays when there was no old one, and when an admin set it or removed it.
     *
     * The caller calls it before the change, flushes, then queues the shelf (ShelfMetadataRefresher::startAgain()): that
     * also removes the file of a cover that goes with the match.
     */
    public function forgetMatch(Shelf $shelf): void
    {
        $isFoundByName = $shelf->getRanobedbId() === null && $shelf->getMangabakaId() !== null;
        if (!$isFoundByName && !$this->metadataRepository->find($shelf->getId())?->isMatchManual()) {
            $this->drop($shelf)->setMatch(false, null);
        }
    }

    /**
     * Removes what came with the match: the locked fields stay, but for a cover of the wrong series.
     */
    private function drop(Shelf $shelf): ShelfMetadata
    {
        $metadata = $this->metadataRepository->findOrNew($shelf);
        $title = $metadata->getProviderTitle();
        if (!$metadata->isLocked('title') && $shelf->getName() === $title && $this->shelfCreator->isNameFree($shelf->getLibrary(), $shelf->getFolderName(), $shelf)) {
            $shelf->setName($shelf->getFolderName());
        }
        $shelf->setMangabakaId(null);
        if ($metadata->getCoverSource() === CoverSource::Provider) {
            $metadata->setCover(CoverSource::Page)->unlock('cover');
        }

        // A name that could not go back to the one of the folder still follows the next title
        return $metadata->fill(null)->setProviderTitle($shelf->getName() === $title ? $title : null);
    }

    private function save(ShelfMetadata $metadata): void
    {
        $this->entityManager->flush();
        $this->covers->clean($metadata->getCoverFolder(), $metadata->getCoverVersion());
    }

    /**
     * Gives a shelf the title of its series, unless an admin wrote its name, or another shelf of the library has the title.
     *
     * @return ?string the title to remember as the last one: still the old one when another shelf has the new one, or the
     *                 name would not follow any more. None when an admin wrote the same name before there were locks: it
     *                 would go with the match
     */
    private function setTitle(Shelf $shelf, ShelfMetadata $metadata, string $title, bool $replaceLocked): ?string
    {
        if (!$replaceLocked && !$metadata->followsTitle((string) $shelf->getName(), $shelf->getFolderName())) {
            return $metadata->isLocked('title') || $title !== $shelf->getName() ? $title : null;
        }
        if (!$this->shelfCreator->isNameFree($shelf->getLibrary(), $title, $shelf)) {
            return $metadata->getProviderTitle();
        }
        $shelf->setName($title);

        return $title;
    }
}
