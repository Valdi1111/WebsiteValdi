<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Repository\ShelfRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A folder of the library with a name. Its main series on RanobeDB is getRanobedbId(), null until one is found by name or
 * given by an admin, and its metadata are in ShelfMetadata.
 */
#[ORM\UniqueConstraint(name: 'IDX_library_name', columns: ['library_id', 'name'])]
#[ORM\UniqueConstraint(name: 'IDX_library_path', columns: ['library_id', 'path'])]
#[ORM\Index(name: 'FK_shelf_library', columns: ['library_id'])]
#[ORM\Table(name: 'book_shelf')]
#[ORM\Entity(repositoryClass: ShelfRepository::class)]
class Shelf
{
    use SeriesSourcesTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Folder of the library, "/Overlord": one shelf per folder in each library */
    #[ORM\Column(length: 255)]
    private ?string $path = null;

    /** Unique in its library */
    #[ORM\Column(length: 255)]
    private ?string $name = null;

    /** The folder was not there at the last "Check files" (FileChecker). The row stays, with its books */
    #[ORM\Column(options: ['default' => false])]
    private bool $missing = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ["default" => new CurrentTimestamp()])]
    private ?\DateTimeInterface $created = null;

    #[ORM\ManyToOne(targetEntity: Library::class, inversedBy: 'shelves')]
    #[ORM\JoinColumn(name: 'library_id', referencedColumnName: 'id', onDelete: 'SET NULL')]
    private ?Library $library = null;

    /** An admin chose its series on RanobeDB: it is certain, also when its titles are not the name of the shelf */
    #[ORM\Column(name: 'ranobedb_manual', options: ['default' => false])]
    private bool $ranobedbManual = false;

    /**
     * @var Collection<int, Book>
     */
    #[ORM\OneToMany(targetEntity: Book::class, mappedBy: 'shelf', indexBy: 'book_id')]
    #[ORM\OrderBy(['url' => \SortDirection::Ascending])]
    private Collection $books;

    /** @var Collection<int, ShelfSeries> */
    #[ORM\OneToMany(targetEntity: ShelfSeries::class, mappedBy: 'shelf', cascade: ['persist'], orphanRemoval: true)]
    private Collection $series;

    /** @var Collection<int, ShelfPart> */
    #[ORM\OneToMany(targetEntity: ShelfPart::class, mappedBy: 'shelf', cascade: ['persist'], orphanRemoval: true)]
    private Collection $parts;

    public function __construct()
    {
        $this->books = new ArrayCollection();
        $this->series = new ArrayCollection();
        $this->parts = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function setPath(string $path): static
    {
        $this->path = $path;

        return $this;
    }

    /**
     * The name of its folder: the one of the shelf until it takes the title of its series, or an admin changes it.
     */
    #[Ignore]
    public function getFolderName(): string
    {
        return trim(substr((string) $this->path, 1));
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function isMissing(): bool
    {
        return $this->missing;
    }

    public function setMissing(bool $missing): static
    {
        $this->missing = $missing;

        return $this;
    }

    public function getCreated(): \DateTimeInterface
    {
        return $this->created;
    }

    #[Ignore]
    public function getLibrary(): ?Library
    {
        return $this->library;
    }

    public function setLibrary(?Library $library): self
    {
        $this->library = $library;

        return $this;
    }

    public function getLibraryId(): ?int
    {
        return $this->getLibrary()?->getId();
    }

    public function isRanobedbManual(): bool
    {
        return $this->ranobedbManual;
    }

    public function setRanobedbManual(bool $ranobedbManual): static
    {
        $this->ranobedbManual = $ranobedbManual;

        return $this;
    }

    /**
     * @return Collection<int, Book>
     */
    #[Ignore]
    public function getBooks(): Collection
    {
        return $this->books;
    }

    public function addBook(Book $book): self
    {
        if (!$this->getBooks()->contains($book)) {
            $this->books[] = $book;
            $book->setShelf($this);
        }

        return $this;
    }

    public function removeBook(Book $book): self
    {
        if ($this->getBooks()->removeElement($book)) {
            if ($book->getShelf() === $this) {
                $book->setShelf(null);
            }
        }

        return $this;
    }

    public function getBooksCount(): int
    {
        return $this->getBooks()->count();
    }

    /**
     * Its series on RanobeDB, the main one first.
     *
     * @return list<ShelfSeries>
     */
    #[Ignore]
    public function getSeries(): array
    {
        $series = $this->series->getValues();
        usort($series, static fn (ShelfSeries $a, ShelfSeries $b): int => [$b->isMain(), $a->getPosition()] <=> [$a->isMain(), $b->getPosition()]);

        return $series;
    }

    #[Ignore]
    public function getMainSeries(): ?ShelfSeries
    {
        return $this->series->findFirst(static fn (int $key, ShelfSeries $series): bool => $series->isMain());
    }

    public function findSeries(int $ranobedbId): ?ShelfSeries
    {
        return $this->series->findFirst(static fn (int $key, ShelfSeries $series): bool => $series->getRanobedbId() === $ranobedbId);
    }

    /**
     * A new one, after the others.
     */
    public function addSeries(int $ranobedbId): ShelfSeries
    {
        $series = new ShelfSeries($this, $ranobedbId, (array_last($this->getSeries())?->getPosition() ?? -1) + 1);
        $this->series->add($series);

        return $series;
    }

    /**
     * Takes a series of another shelf. One that this shelf has already stays as it is, unless it is the main one there.
     */
    public function copySeries(ShelfSeries $series): void
    {
        $own = $this->findSeries($series->getRanobedbId());
        if ($own === null || $series->isMain()) {
            ($own ?? $this->addSeries($series->getRanobedbId()))->copyFrom($series);
        }
    }

    public function removeSeries(ShelfSeries $series): void
    {
        $this->series->removeElement($series);
    }

    /**
     * What is known of its sub-folders. Not each of them has a row, and one whose books are gone can still have it.
     *
     * @return list<ShelfPart>
     */
    #[Ignore]
    public function getParts(): array
    {
        return $this->parts->getValues();
    }

    public function findPart(string $folder): ?ShelfPart
    {
        return $this->parts->findFirst(static fn (int $key, ShelfPart $part): bool => $part->getFolder() === $folder);
    }

    /**
     * The row of a sub-folder, a new one when it has none yet.
     */
    public function findOrNewPart(string $folder): ShelfPart
    {
        $part = $this->findPart($folder);
        if ($part === null) {
            $this->parts->add($part = new ShelfPart($this, $folder));
        }

        return $part;
    }

    public function removePart(ShelfPart $part): void
    {
        $this->parts->removeElement($part);
    }

    /**
     * Takes what another shelf knows of a sub-folder, with the series that an admin chose for it. What this shelf knows
     * of the same one counts more, unless an admin wrote something only in the other one.
     */
    public function copyPart(ShelfPart $part, ?ShelfSeries $chosen): void
    {
        $own = $this->findPart($part->getFolder());
        if ($own === null || ($part->isEdited() && !$own->isEdited())) {
            $this->findOrNewPart($part->getFolder())->takeAll($part);
            if ($chosen !== null && $this->findSeries($chosen->getRanobedbId()) === null) {
                $this->addSeries($chosen->getRanobedbId())->copyFrom($chosen)->setRelation(null);
            }
        }
    }
}
