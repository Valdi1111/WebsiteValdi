<?php

namespace App\MangaBundle\Entity;

use App\CoreBundle\Entity\MetadataFieldsTrait;
use App\CoreBundle\Model\Metadata\MetadataInterface;
use App\CoreBundle\Model\Metadata\MetadataVolume;
use App\MangaBundle\Repository\PartMetadataRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What a volume is about, from MangaBaka or written by an admin, and the cover an admin chose for a volume or a chapter.
 * A part without any of it has no row.
 *
 * Mapped only from this side, as SeriesMetadata.
 */
#[ORM\Table(name: 'manga_part_metadata')]
#[ORM\Entity(repositoryClass: PartMetadataRepository::class)]
class PartMetadata implements MetadataInterface
{
    use MetadataFieldsTrait;

    /** The ones that can be locked here. The kind and the number are in Part */
    public const array FIELDS = ['description', 'release_date', 'cover'];

    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Part::class)]
    #[ORM\JoinColumn(name: 'part_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Part $part;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $releaseDate = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $isbn = null;

    public function __construct(Part $part)
    {
        $this->part = $part;
    }

    public function getPart(): Part
    {
        return $this->part;
    }

    public function getCoverFolder(): string
    {
        return 'parts/' . $this->part->getId();
    }

    /**
     * What MangaBaka says, or null when it has no such volume. The locked fields stay.
     */
    public function fill(?MetadataVolume $data, ?\DateTimeImmutable $fetched = null): static
    {
        $this->description = $this->isLocked('description') ? $this->description : $data?->description;
        if (!$this->isLocked('release_date')) {
            $this->setReleaseDate($data?->date);
        }
        $this->isbn = $data?->isbn;
        $this->fetched = $fetched;

        return $this;
    }

    /**
     * What an admin writes. The fields that change are locked.
     *
     * @param ?string $releaseDate "2021-11-09"
     */
    public function edit(?string $description, ?string $releaseDate): static
    {
        if ($description !== $this->description) {
            $this->description = $description;
            $this->lock('description');
        }
        if ($releaseDate !== $this->getReleaseDate()) {
            $this->setReleaseDate($releaseDate);
            $this->lock('release_date');
        }

        return $this;
    }

    /**
     * The automatic cover of a part is its first page: any other one was chosen.
     */
    public function hasChosenCover(): bool
    {
        return $this->isLocked('cover') || $this->coverVersion !== null;
    }

    /**
     * Whether the row can go.
     */
    public function isEmpty(): bool
    {
        return $this->description === null
            && $this->releaseDate === null
            && $this->isbn === null
            && $this->coverVersion === null
            && $this->lockedFields === [];
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return string|null "2021-11-09"
     */
    public function getReleaseDate(): ?string
    {
        return $this->releaseDate?->format('Y-m-d');
    }

    /**
     * Doctrine compares the dates as objects: the same day must stay the same object, or each refresh would write it.
     */
    private function setReleaseDate(?string $date): void
    {
        if ($date !== $this->getReleaseDate()) {
            $this->releaseDate = $date === null ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: null);
        }
    }

    public function getIsbn(): ?string
    {
        return $this->isbn;
    }
}
