<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Repository\BookMetadataRepository;
use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

/**
 * Metadata of a book, read from the package document of its file by EpubMetadataExtractor (BookMetadataUpdater).
 */
#[ORM\Table(name: 'book_metadata')]
#[ORM\Entity(repositoryClass: BookMetadataRepository::class)]
class BookMetadata
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Book::class, inversedBy: 'bookMetadata')]
    #[ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Book $book = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $identifier = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $title = null;

    /** Authors, joined with ", " (EpubMetadata::getAuthors()) */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $creator = null;

    /**
     * Every creator and contributor with its role, in display order
     *
     * @var list<array{name: string, role: ?string, file_as: ?string, kind: 'creator'|'contributor'}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $creators = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $publisher = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $language = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $rights = null;

    /** Publication day */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publication = null;

    /** Last modification of the file's content, as the file declares it, in UTC */
    #[ORM\Column(type: WallClockDateTimeImmutableType::NAME, nullable: true)]
    private ?\DateTimeImmutable $modified = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $series = null;

    /** Volume number in the series ("7.5" happens) */
    #[ORM\Column(type: Types::DECIMAL, precision: 6, scale: 2, nullable: true)]
    private ?string $seriesIndex = null;

    #[ORM\Column(options: ["default" => "0"])]
    private bool $cover = false;

    /** Zip entry of the cover image */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $coverPath = null;

    /** Changes when the cover image changes (CRC of its entry): appended to the thumbnail URLs */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $coverVersion = null;

    #[Ignore]
    public function getBook(): ?Book
    {
        return $this->book;
    }

    public function setBook(?Book $book): self
    {
        $this->book = $book;

        return $this;
    }

    public function getBookId(): ?int
    {
        return $this->getBook()?->getId();
    }

    #[Groups(['book:metadata'])]
    public function getIdentifier(): ?string
    {
        return $this->identifier;
    }

    public function setIdentifier(?string $identifier): static
    {
        $this->identifier = $identifier;

        return $this;
    }

    #[Groups(['book:list', 'book:metadata'])]
    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    #[Groups(['book:list', 'book:metadata'])]
    public function getCreator(): ?string
    {
        return $this->creator;
    }

    public function setCreator(?string $creator): static
    {
        $this->creator = $creator;

        return $this;
    }

    /**
     * @return list<array{name: string, role: ?string, file_as: ?string, kind: 'creator'|'contributor'}>|null
     */
    #[Groups(['book:metadata'])]
    public function getCreators(): ?array
    {
        return $this->creators;
    }

    /**
     * @param list<array{name: string, role: ?string, file_as: ?string, kind: 'creator'|'contributor'}>|null $creators
     */
    public function setCreators(?array $creators): static
    {
        $this->creators = $creators;

        return $this;
    }

    #[Groups(['book:metadata'])]
    public function getPublisher(): ?string
    {
        return $this->publisher;
    }

    public function setPublisher(?string $publisher): static
    {
        $this->publisher = $publisher;

        return $this;
    }

    #[Groups(['book:metadata'])]
    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(?string $language): static
    {
        $this->language = $language;

        return $this;
    }

    #[Groups(['book:metadata'])]
    public function getRights(): ?string
    {
        return $this->rights;
    }

    public function setRights(?string $rights): static
    {
        $this->rights = $rights;

        return $this;
    }

    /** A day, not an instant: serialized as "Y-m-d" so no time zone can move it */
    #[Groups(['book:metadata'])]
    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    public function getPublication(): ?\DateTimeImmutable
    {
        return $this->publication;
    }

    public function setPublication(?\DateTimeImmutable $publication): static
    {
        $this->publication = $publication;

        return $this;
    }

    #[Groups(['book:metadata'])]
    public function getModified(): ?\DateTimeImmutable
    {
        return $this->modified;
    }

    /** Stored as the UTC wall-clock time (WallClockDateTimeImmutableType) */
    public function setModified(?\DateTimeImmutable $modified): static
    {
        $this->modified = $modified?->setTimezone(new \DateTimeZone('UTC'));

        return $this;
    }

    #[Groups(['book:list', 'book:metadata'])]
    public function getSeries(): ?string
    {
        return $this->series;
    }

    public function setSeries(?string $series): static
    {
        $this->series = $series;

        return $this;
    }

    #[Groups(['book:list', 'book:metadata'])]
    public function getSeriesIndex(): ?string
    {
        return $this->seriesIndex;
    }

    public function setSeriesIndex(?string $seriesIndex): static
    {
        $this->seriesIndex = $seriesIndex;

        return $this;
    }

    #[Groups(['book:list', 'book:metadata'])]
    public function hasCover(): bool
    {
        return $this->cover;
    }

    public function setCover(bool $cover): static
    {
        $this->cover = $cover;

        return $this;
    }

    #[Ignore]
    public function getCoverPath(): ?string
    {
        return $this->coverPath;
    }

    #[Ignore]
    public function getCoverVersion(): ?string
    {
        return $this->coverVersion;
    }

    /**
     * Cover entry and version together; no entry means no cover.
     */
    public function setCoverEntry(?string $coverPath, ?string $coverVersion): static
    {
        $this->coverPath = $coverPath;
        $this->coverVersion = $coverPath === null ? null : $coverVersion;
        $this->cover = $coverPath !== null;

        return $this;
    }

}
