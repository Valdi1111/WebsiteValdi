<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Repository\ShelfRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ORM\UniqueConstraint(name: 'IDX_library_name', columns: ['library_id', 'name'])]
#[ORM\UniqueConstraint(name: 'IDX_library_path', columns: ['library_id', 'path'])]
#[ORM\Index(name: 'FK_shelf_library', columns: ['library_id'])]
#[ORM\Table(name: 'book_shelf')]
#[ORM\Entity(repositoryClass: ShelfRepository::class)]
class Shelf
{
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

    /** The series of the shelf on RanobeDB, null until one is found by name or given by an admin */
    #[ORM\Column(name: 'ranobedb_id', nullable: true)]
    private ?int $ranobedbId = null;

    /** An admin chose that series: it is certain, also when its titles are not the name of the shelf */
    #[ORM\Column(name: 'ranobedb_manual', options: ['default' => false])]
    private bool $ranobedbManual = false;

    /** The series of the shelf on MangaBaka, null when it is not matched with any (ShelfMetadata) */
    #[ORM\Column(name: 'mangabaka_id', nullable: true)]
    private ?int $mangabakaId = null;

    /** The web page an admin says the files come from */
    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $originalUrl = null;

    /** Who translated it, as an admin writes it */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $translationGroup = null;

    /**
     * @var Collection<int, Book>
     */
    #[ORM\OneToMany(targetEntity: Book::class, mappedBy: 'shelf', indexBy: 'book_id')]
    #[ORM\OrderBy(['url' => \SortDirection::Ascending])]
    private Collection $books;

    /** @var Collection<int, ShelfSeries> */
    #[ORM\OneToMany(targetEntity: ShelfSeries::class, mappedBy: 'shelf', cascade: ['persist'], orphanRemoval: true)]
    private Collection $series;

    public function __construct()
    {
        $this->books = new ArrayCollection();
        $this->series = new ArrayCollection();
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
     * The name of its folder: the one of the shelf until somebody changes it.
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

    public function getRanobedbId(): ?int
    {
        return $this->ranobedbId;
    }

    public function setRanobedbId(?int $ranobedbId): static
    {
        $this->ranobedbId = $ranobedbId;

        return $this;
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

    public function getMangabakaId(): ?int
    {
        return $this->mangabakaId;
    }

    public function setMangabakaId(?int $mangabakaId): static
    {
        $this->mangabakaId = $mangabakaId;

        return $this;
    }

    public function getOriginalUrl(): ?string
    {
        return $this->originalUrl;
    }

    public function setOriginalUrl(?string $originalUrl): static
    {
        $this->originalUrl = $originalUrl;

        return $this;
    }

    public function getTranslationGroup(): ?string
    {
        return $this->translationGroup;
    }

    public function setTranslationGroup(?string $translationGroup): static
    {
        $this->translationGroup = $translationGroup;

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
     * Its series on RanobeDB, the main one first, also the hidden ones.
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

}
