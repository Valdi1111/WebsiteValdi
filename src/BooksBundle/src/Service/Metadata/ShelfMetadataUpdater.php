<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Entity\ShelfPart;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\ShelfCreator;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Brings the metadata of a shelf, or of one of its sub-folders, in line with MangaBaka, sets or removes its match, and gives
 * the shelf its title.
 *
 * MangaBaka is read before anything changes, so after an error the metadata are as they were. The rows are then read
 * again, and an edit that an admin saved meanwhile counts, with its locks. A locked field stays, unless the admin asked to
 * replace the locked ones too: they are then unlocked.
 *
 * The name of the shelf is the title of its series on RanobeDB, never the one of MangaBaka, which splits some series into
 * parts or gives them the title of their first volume. So a match does not change it. Its status is the one of RanobeDB too,
 * when it knows it (ShelfMetadata::takeStatus()). A sub-folder has neither, since its part can be over before the series.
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
     * @param bool    $manual the match is the choice of an admin
     * @param ?string $folder the name of one of its sub-folders, null for the shelf itself
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     * @throws MetadataException         when MangaBaka does not have the series, or an admin matches a shelf that was
     *                                   deleted meanwhile
     */
    public function update(Shelf $shelf, int $mangabakaId, bool $replaceLocked = false, bool $manual = false, ?string $folder = null): void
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
        $owner = $folder === null ? $shelf : $shelf->findOrNewPart($folder);
        if (!$manual && $owner->getMangabakaId() === null && $shelf->getRanobedbId() !== $ranobedbId) {
            return;
        }
        $this->write($owner, $mangabakaId, $data, $replaceLocked, $manual);
    }

    /**
     * Writes what MangaBaka says of the sub-folders of a shelf (ShelfMatcher::findParts()). The shelf is first read again, and
     * nothing changes when an admin gave it another match meanwhile, or removed it: the ones of its sub-folders may come from
     * the old one. The row of a folder without books goes, unless an admin wrote something there.
     *
     * @param array<string, array{int, MetadataSeries}> $series  by the name of the folder
     * @param list<string>                              $folders the ones with books
     */
    public function updateParts(Shelf $shelf, array $series, array $folders, bool $replaceLocked): void
    {
        $mangabakaId = $shelf->getMangabakaId();
        if (!$this->metadataRepository->reload($shelf) || $shelf->getMangabakaId() !== $mangabakaId) {
            return;
        }
        foreach ($series as $folder => [$id, $data]) {
            $this->write($shelf->findOrNewPart($folder), $id, $data, $replaceLocked);
        }
        foreach ($shelf->getParts() as $part) {
            if (!in_array($part->getFolder(), $folders, true) && !$part->isEdited()) {
                $shelf->removePart($part);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * Not over another match that an admin set, or removed.
     *
     * @param int $mangabakaId the id that was asked for
     */
    private function write(Shelf|ShelfPart $owner, int $mangabakaId, MetadataSeries $data, bool $replaceLocked, bool $manual = false): void
    {
        $old = $owner->getMangabakaId();
        // The old id of a series that was merged into another one on MangaBaka is still the same series
        $sameMatch = in_array($old, [$mangabakaId, $data->id], true);
        if (!$manual && !$sameMatch && ($old !== null || $this->find($owner)?->isMatchManual())) {
            return;
        }

        $metadata = $old === null || $sameMatch ? $this->findOrNew($owner) : $this->drop($owner);
        $now = $this->clock->now();
        if ($replaceLocked) {
            // The name has nothing to take from here, see rename()
            $metadata->setCover(CoverSource::Page)->setLockedFields($metadata->isLocked('title') ? ['title'] : []);
        }
        $title = $metadata->getProviderTitle();
        $metadata->fill($data, $now)->setProviderTitle($title)->setMatch($manual || $metadata->isMatchManual(), $now);
        $owner->setMangabakaId($data->id);
        $this->save($metadata);
    }

    /**
     * Gives a shelf the title that its series has on RanobeDB, unless an admin wrote its name, or another shelf of the
     * library has the title. The caller has just read the shelf again (ShelfMatcher::readSeries()).
     */
    public function rename(Shelf $shelf, string $title, bool $replaceLocked = false): void
    {
        $metadata = $this->metadataRepository->findOrNew($shelf);
        if ($replaceLocked) {
            $metadata->unlock('title');
        } elseif (!$metadata->followsTitle((string) $shelf->getName(), $shelf->getFolderName())) {
            // Not remembered when an admin wrote the same name before there were locks: it would go with the series
            $metadata->setProviderTitle($metadata->isLocked('title') || $title !== $shelf->getName() ? $title : null);
            $this->entityManager->flush();

            return;
        }
        // Otherwise the last title stays the old one: with the new one the name would not follow any more
        if ($this->shelfCreator->isNameFree($shelf->getLibrary(), $title, $shelf)) {
            $shelf->setName($title);
            $metadata->setProviderTitle($title);
        }
        $this->entityManager->flush();
    }

    /**
     * Remembers that a shelf was looked for on MangaBaka and not found. Nothing changes when an admin matched it meanwhile.
     *
     * @return bool whether it has no match
     */
    public function leaveUnmatched(Shelf $shelf): bool
    {
        if (!$this->metadataRepository->reload($shelf) || $shelf->getMangabakaId() !== null) {
            return false;
        }
        $metadata = $this->metadataRepository->findOrNew($shelf);
        $this->save($metadata->setMatch($metadata->isMatchManual(), $this->clock->now()));

        return true;
    }

    /**
     * Removes the match, which the automatic one does not set again.
     *
     * @param ?string $folder as in update()
     */
    public function unmatch(Shelf $shelf, ?string $folder = null): void
    {
        $this->save($this->drop($folder === null ? $shelf : $shelf->findOrNewPart($folder))->setMatch(true, $this->clock->now()));
    }

    /**
     * For a shelf that gets another series on RanobeDB: the title of the old one goes, so the name is again the one of the
     * folder, and so does an automatic match, which may come from it. The match stays when there was no old one. A shelf
     * without a match is looked for again.
     *
     * The caller calls it before the change, flushes, then queues the shelf (ShelfMetadataRefresher::startAgain()): that
     * also removes the file of a cover that goes with the match.
     */
    public function forgetSeries(Shelf $shelf): void
    {
        $metadata = $this->metadataRepository->findOrNew($shelf);
        $title = $metadata->getProviderTitle();
        if (!$metadata->isLocked('title') && $shelf->getName() === $title && $this->shelfCreator->isNameFree($shelf->getLibrary(), $shelf->getFolderName(), $shelf)) {
            $shelf->setName($shelf->getFolderName());
        }
        // A name that could not go back to the one of the folder still follows the next title
        $metadata->setProviderTitle($shelf->getName() === $title ? $title : null);
        if (!$metadata->isMatchManual() && ($shelf->getRanobedbId() !== null || $shelf->getMangabakaId() === null)) {
            $this->drop($shelf)->setMatch(false, null);
        }
    }

    /**
     * Removes what came with the match: the locked fields stay, but for a cover of the wrong series. The matches that were
     * found for the sub-folders of a shelf go too, because they were looked for in its saga.
     */
    private function drop(Shelf|ShelfPart $owner): ShelfMetadata|ShelfPart
    {
        $metadata = $this->findOrNew($owner);
        $owner->setMangabakaId(null);
        foreach ($owner instanceof Shelf ? $owner->getParts() : [] as $part) {
            if (!$part->isMatchManual()) {
                $this->drop($part);
            }
        }
        if ($metadata->getCoverSource() === CoverSource::Provider) {
            $metadata->setCover(CoverSource::Page)->unlock('cover');
        }
        $title = $metadata->getProviderTitle();

        return $metadata->fill(null)->setProviderTitle($title);
    }

    /**
     * The metadata of a shelf have a row of their own, the ones of a sub-folder are in its row.
     */
    private function find(Shelf|ShelfPart $owner): ShelfMetadata|ShelfPart|null
    {
        return $owner instanceof ShelfPart ? $owner : $this->metadataRepository->find($owner->getId());
    }

    private function findOrNew(Shelf|ShelfPart $owner): ShelfMetadata|ShelfPart
    {
        return $owner instanceof ShelfPart ? $owner : $this->metadataRepository->findOrNew($owner);
    }

    private function save(ShelfMetadata|ShelfPart $metadata): void
    {
        if ($metadata instanceof ShelfMetadata) {
            $metadata->takeStatus();
        }
        $this->entityManager->flush();
        if ($metadata instanceof ShelfMetadata) {
            $this->covers->clean($metadata->getCoverFolder(), $metadata->getCoverVersion());
        }
    }
}
