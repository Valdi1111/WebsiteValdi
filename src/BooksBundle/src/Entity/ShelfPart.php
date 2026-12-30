<?php

namespace App\BooksBundle\Entity;

use App\CoreBundle\Entity\SeriesMetadataTrait;
use App\CoreBundle\Model\Metadata\SeriesMetadataInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * A sub-folder of a shelf, which is a section of its page: its series and its metadata, as the ones of a shelf (Shelf and
 * ShelfMetadata) but for a name and a cover, which it does not have. A sub-folder without a row has nothing of its own.
 *
 * getRanobedbId() is only what an admin chose: its books then belong to that series, whatever their titles say
 * (ShelfSeriesSorter).
 */
#[ORM\UniqueConstraint(name: 'IDX_shelf_folder', columns: ['shelf_id', 'folder'])]
#[ORM\Table(name: 'book_shelf_part')]
#[ORM\Entity]
class ShelfPart implements SeriesMetadataInterface
{
    use SeriesMetadataTrait;
    use SeriesSourcesTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Shelf::class, inversedBy: 'parts')]
    #[ORM\JoinColumn(name: 'shelf_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Shelf $shelf;

    /** The name of the first folder below the shelf (BookFolderGrouper), compared byte by byte as the disk does */
    #[ORM\Column(length: 255, options: ['collation' => 'utf8mb4_bin'])]
    private string $folder;

    public function __construct(Shelf $shelf, string $folder)
    {
        $this->shelf = $shelf;
        $this->folder = $folder;
    }

    /**
     * The same folder in another shelf (ShelfRelinker).
     */
    public function copyTo(Shelf $shelf): self
    {
        $copy = clone $this;
        $copy->id = null;
        $copy->shelf = $shelf;

        return $copy;
    }

    /**
     * Whether an admin wrote or chose something here. The row then stays when its folder has no book any more: the files may
     * come back, or be relinked.
     */
    public function isEdited(): bool
    {
        return $this->ranobedbId !== null || $this->originalUrl !== null || $this->translationGroup !== null
            || $this->matchManual || $this->isCorrected();
    }

    public function getFolder(): string
    {
        return $this->folder;
    }

    /**
     * It is always empty: no cover is chosen for a sub-folder.
     */
    public function getCoverFolder(): string
    {
        return 'sections/' . $this->id;
    }
}
