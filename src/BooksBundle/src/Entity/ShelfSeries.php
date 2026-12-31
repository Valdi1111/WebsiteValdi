<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Model\RanobeDbSeries;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One of the series that a shelf holds, as RanobeDB has it: the main one (Shelf::getRanobedbId()), one that RanobeDB
 * relates to it, or one that an admin chose for a sub-folder (ShelfPart::getRanobedbId()).
 *
 * @phpstan-import-type Volume from RanobeDbSeries
 */
#[ORM\UniqueConstraint(name: 'IDX_shelf_ranobedb', columns: ['shelf_id', 'ranobedb_id'])]
#[ORM\Table(name: 'book_shelf_series')]
#[ORM\Entity]
class ShelfSeries
{
    /** The relation of the main one */
    public const string MAIN = 'main';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Shelf::class, inversedBy: 'series')]
    #[ORM\JoinColumn(name: 'shelf_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Shelf $shelf;

    #[ORM\Column(name: 'ranobedb_id')]
    private int $ranobedbId;

    #[ORM\Column(length: 255)]
    private string $title = '';

    /** @var list<string> every title, to recognise its books */
    #[ORM\Column(type: Types::JSON)]
    private array $titles = [];

    /** MAIN, or what RanobeDB says: "side story", "prequel"... Null for one that is here only as the choice of an admin */
    #[ORM\Column(length: 30, nullable: true)]
    private ?string $relation = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $position;

    /** @var list<Volume> as RanobeDbSeries::$volumes */
    #[ORM\Column(type: Types::JSON)]
    private array $volumes = [];

    /** RanobeDbSeries::$status */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $status = null;

    public function __construct(Shelf $shelf, int $ranobedbId, int $position)
    {
        $this->shelf = $shelf;
        $this->ranobedbId = $ranobedbId;
        $this->position = $position;
    }

    /**
     * What RanobeDB says of it now.
     */
    public function fill(RanobeDbSeries $series): static
    {
        $this->title = $series->name;
        $this->titles = $series->titles;
        $this->volumes = $series->volumes;
        $this->status = $series->status;

        return $this;
    }

    /**
     * The same series in another shelf (ShelfRelinker).
     */
    public function copyFrom(self $series): static
    {
        $this->title = $series->title;
        $this->titles = $series->titles;
        $this->relation = $series->relation;
        $this->volumes = $series->volumes;
        $this->status = $series->status;

        return $this;
    }

    public function getRanobedbId(): int
    {
        return $this->ranobedbId;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * @return list<string>
     */
    public function getTitles(): array
    {
        return $this->titles;
    }

    public function isMain(): bool
    {
        return $this->relation === self::MAIN;
    }

    public function getRelation(): ?string
    {
        return $this->relation;
    }

    public function setRelation(?string $relation): static
    {
        $this->relation = $relation;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    /**
     * @return list<Volume>
     */
    public function getVolumes(): array
    {
        return $this->volumes;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }
}
