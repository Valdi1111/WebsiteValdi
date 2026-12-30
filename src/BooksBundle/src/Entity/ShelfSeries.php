<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Model\RanobeDbSeries;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One of the series that a shelf holds, as RanobeDB has it: the main one (Shelf::getRanobedbId()), one that RanobeDB
 * relates to it, or one that an admin added.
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

    /** MAIN, or what RanobeDB says: "side story", "prequel"... Null for one that an admin added */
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

    /** An admin added it. MANUAL is a reserved word of MySQL 8.4 */
    #[ORM\Column(name: 'is_manual', options: ['default' => false])]
    private bool $manual = false;

    /** An admin took it away, and RanobeDB still relates it: without the row it would come back */
    #[ORM\Column(options: ['default' => false])]
    private bool $hidden = false;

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
        $this->manual = $series->manual;
        $this->hidden = $series->hidden;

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

    public function isManual(): bool
    {
        return $this->manual;
    }

    public function setManual(bool $manual): static
    {
        $this->manual = $manual;

        return $this;
    }

    public function isHidden(): bool
    {
        return $this->hidden;
    }

    public function setHidden(bool $hidden): static
    {
        $this->hidden = $hidden;

        return $this;
    }
}
