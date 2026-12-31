<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\CoreBundle\Entity\SeriesMetadataTrait;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\CoreBundle\Model\Metadata\SeriesMetadataInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the series of a shelf is about, from MangaBaka or written by an admin, and its cover. The title is the name of the
 * shelf, the artists are the illustrators, and the series of MangaBaka it is matched with is Shelf::getMangabakaId().
 *
 * Mapped only from this side: an inverse one-to-one on Shelf would be loaded with every shelf of the index.
 */
#[ORM\Table(name: 'book_shelf_metadata')]
#[ORM\Entity(repositoryClass: ShelfMetadataRepository::class)]
class ShelfMetadata implements SeriesMetadataInterface
{
    use SeriesMetadataTrait;

    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Shelf::class)]
    #[ORM\JoinColumn(name: 'shelf_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Shelf $shelf;

    public function __construct(Shelf $shelf)
    {
        $this->shelf = $shelf;
    }

    public function getShelf(): Shelf
    {
        return $this->shelf;
    }

    /**
     * The status of the main series on RanobeDB, when it knows it: MangaBaka splits some series into parts, and says that the
     * first one is over. Without a match nothing else gives one, so an unknown status empties it.
     */
    public function takeStatus(): static
    {
        $status = match ($this->shelf->getMainSeries()?->getStatus()) {
            'ongoing' => MetadataStatus::Releasing,
            'hiatus', 'stalled' => MetadataStatus::Hiatus,
            'completed' => MetadataStatus::Completed,
            'cancelled' => MetadataStatus::Cancelled,
            default => null,
        };
        if (($status !== null || $this->shelf->getMangabakaId() === null) && !$this->isLocked('status')) {
            $this->status = $status;
        }

        return $this;
    }

    public function getCoverFolder(): string
    {
        return 'shelves/' . $this->shelf->getId();
    }
}
