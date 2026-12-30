<?php

namespace App\CoreBundle\Service\Metadata;

use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The metadata and the stored covers of two rows that become one, when a file or a folder is relinked: what an admin
 * corrected in the one that goes passes to the one that stays. Where both were corrected, the one that stays counts.
 *
 * The caller flushes, and removes the row that goes only after this: its covers go with it.
 */
abstract class AbstractRelinkedMetadata
{
    public function __construct(
        private readonly CoverStore             $covers,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param bool $takeAll everything the row that goes says, and not only what was corrected
     */
    protected function join(MetadataInterface $own, bool $takeAll, MetadataInterface $dropped): void
    {
        $version = $own->getCoverVersion();
        if ($takeAll) {
            $before = clone $own;
            $own->copyFrom($dropped)->adopt($before, true);
        } else {
            $own->adopt($dropped);
        }
        $this->entityManager->persist($own);
        // Not left to the foreign key: Doctrine refuses to go on with metadata whose owner it has deleted
        $this->entityManager->remove($dropped);

        if ($own->getCoverVersion() !== $version) {
            $image = $this->covers->read((string) $dropped->getCoverPath());
            if ($image === null) {
                $own->setCover(CoverSource::Page);
            } else {
                $this->covers->write((string) $own->getCoverPath(), $image);
            }
            $this->covers->clean($own->getCoverFolder(), $own->getCoverVersion());
        }
    }
}
