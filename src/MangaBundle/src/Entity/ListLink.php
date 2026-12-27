<?php

namespace App\MangaBundle\Entity;

use App\BooksBundle\Entity\Shelf;
use App\MangaBundle\Repository\ListLinkRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the user owns of an entry of the list: a series of the library, or a shelf of the books for a light novel. Its
 * key is the one of the entry (ListManga), whose row is deleted and written again at each refresh of the list.
 *
 * Found by title (ListLinker), or chosen by an admin. Without a series and a shelf the admin said that there is none.
 */
#[ORM\Index(name: 'FK_manga_list_link_series', columns: ['series_id'])]
#[ORM\Index(name: 'FK_manga_list_link_shelf', columns: ['shelf_id'])]
#[ORM\Table(name: 'manga_list_link')]
#[ORM\Entity(repositoryClass: ListLinkRepository::class)]
class ListLink
{
    #[ORM\Id]
    #[ORM\Column]
    private int $id;

    #[ORM\Id]
    #[ORM\Column(length: 50)]
    private string $tracker;

    #[ORM\ManyToOne(targetEntity: Series::class)]
    #[ORM\JoinColumn(name: 'series_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Series $series = null;

    #[ORM\ManyToOne(targetEntity: Shelf::class)]
    #[ORM\JoinColumn(name: 'shelf_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Shelf $shelf = null;

    /** Chosen by an admin: the search by title never changes it */
    #[ORM\Column(options: ['default' => false])]
    private bool $manual = false;

    public function __construct(ListManga $entry)
    {
        $this->id = $entry->getId();
        $this->tracker = $entry->getTracker();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getTracker(): string
    {
        return $this->tracker;
    }

    public function getSeries(): ?Series
    {
        return $this->series;
    }

    public function getShelf(): ?Shelf
    {
        return $this->shelf;
    }

    public function setTarget(Series|Shelf|null $target): static
    {
        $this->series = $target instanceof Series ? $target : null;
        $this->shelf = $target instanceof Shelf ? $target : null;

        return $this;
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
}
