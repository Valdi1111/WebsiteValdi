<?php

namespace App\MangaBundle\Entity;

use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A manga or a manhwa: a folder right inside the folder of its library.
 */
#[ORM\Index(name: 'FK_manga_series_library', columns: ['library_id'])]
#[ORM\UniqueConstraint(name: 'IDX_manga_series_library_path', columns: ['library_id', 'path'])]
#[ORM\Table(name: 'manga_series')]
#[ORM\Entity(repositoryClass: SeriesRepository::class)]
class Series
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Null only for a series stored before the libraries, until the scan of the one that holds its folder */
    #[ORM\ManyToOne(targetEntity: Library::class)]
    #[ORM\JoinColumn(name: 'library_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Library $library;

    /** The name of the folder, compared byte by byte as the disk does: the default collation ignores case and accents */
    #[ORM\Column(length: 255, options: ['collation' => 'utf8mb4_bin'])]
    private string $path;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 20, enumType: ReadingMode::class, options: ['default' => ReadingMode::Automatic])]
    private ReadingMode $readingMode = ReadingMode::Automatic;

    /** The last scan did not find the folder */
    #[ORM\Column(options: ['default' => false])]
    private bool $missing = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $created;

    /** When the last scan that found a new part ran */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $updated;

    /** The series on MangaBaka, null when it has none for the entries of the list linked to this one */
    #[ORM\Column(name: 'mangabaka_id', nullable: true)]
    private ?int $mangabakaId = null;

    /**
     * Its volumes in English, also the announced ones, as MangaBakaClient::getVolumes() reads them. Empty without one
     *
     * @var list<array{number: float, date: string}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $releases = null;

    /** When they were read, null when they never were */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $releasesChecked = null;

    public function __construct(Library $library, string $path)
    {
        $this->library = $library;
        $this->path = $path;
        $this->title = $path;
        $this->created = new \DateTimeImmutable();
        $this->updated = $this->created;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLibrary(): ?Library
    {
        return $this->library;
    }

    public function getLibraryId(): ?int
    {
        return $this->library?->getId();
    }

    public function setLibrary(Library $library): static
    {
        $this->library = $library;

        return $this;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getReadingMode(): ReadingMode
    {
        return $this->readingMode;
    }

    public function setReadingMode(ReadingMode $readingMode): static
    {
        $this->readingMode = $readingMode;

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

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }

    public function getUpdated(): \DateTimeImmutable
    {
        return $this->updated;
    }

    public function setUpdated(\DateTimeImmutable $updated): static
    {
        $this->updated = $updated;

        return $this;
    }

    public function getMangabakaId(): ?int
    {
        return $this->mangabakaId;
    }

    /**
     * @return list<array{number: float, date: string}>|null
     */
    public function getReleases(): ?array
    {
        return $this->releases;
    }

    public function getReleasesChecked(): ?\DateTimeImmutable
    {
        return $this->releasesChecked;
    }

    /**
     * @param list<array{number: float, date: string}> $releases
     */
    public function setReleases(?int $mangabakaId, array $releases, \DateTimeImmutable $checked): static
    {
        $this->mangabakaId = $mangabakaId;
        $this->releases = $releases;
        $this->releasesChecked = $checked;

        return $this;
    }

    /**
     * For a series that lost a link: they may be the ones of another manga.
     */
    public function forgetReleases(): static
    {
        $this->mangabakaId = null;
        $this->releases = null;
        $this->releasesChecked = null;

        return $this;
    }
}
