<?php

namespace App\BooksBundle\Service\Relink;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\CoreBundle\Service\Metadata\AbstractRelinkedMetadata;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The metadata of two shelves that become one (ShelfRelinker).
 */
class RelinkedMetadata extends AbstractRelinkedMetadata
{
    public function __construct(
        private readonly ShelfMetadataRepository $metadataRepository,
        CoverStore                               $covers,
        EntityManagerInterface                   $entityManager,
    ) {
        parent::__construct($covers, $entityManager);
    }

    /**
     * Also the match with MangaBaka, when the shelf that stays has none.
     *
     * The caller has given it the series on RanobeDB already, when it had none.
     *
     * @return ?string the title that the other shelf took from the same series on RanobeDB, or the name that an admin wrote
     *                 for it: the shelf that stays can take it once the other one is deleted, since a name is unique. Null
     *                 when it keeps its own
     */
    public function keepShelf(Shelf $kept, Shelf $dropped): ?string
    {
        $own = $this->metadataRepository->find($kept->getId());
        $metadata = $this->metadataRepository->find($dropped->getId());
        $isMatchTaken = $kept->getMangabakaId() === null && $dropped->getMangabakaId() !== null;
        $title = $metadata?->getProviderTitle();
        // Not in place of a name that an admin wrote before there were locks
        $isTitleTaken = $title !== null && $title === $dropped->getName() && $kept->getRanobedbId() === $dropped->getRanobedbId()
            && ($own ?? new ShelfMetadata($kept))->followsTitle((string) $kept->getName(), $kept->getFolderName());
        $isNameTaken = $isTitleTaken || ($metadata?->isLocked('title') && !$own?->isLocked('title'));
        if ($isMatchTaken) {
            $kept->setMangabakaId($dropped->getMangabakaId());
        }
        if ($metadata !== null) {
            $title = $isTitleTaken ? $title : $own?->getProviderTitle();
            $isAllTaken = $own === null || $isMatchTaken;
            $own ??= new ShelfMetadata($kept);
            $this->join($own, $isAllTaken, $metadata);
            $own->setProviderTitle($title);
        }

        return $isNameTaken ? $dropped->getName() : null;
    }
}
