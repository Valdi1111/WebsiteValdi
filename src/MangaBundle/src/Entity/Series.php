<?php

namespace App\MangaBundle\Entity;

use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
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

    #[ORM\ManyToOne(targetEntity: Library::class)]
    #[ORM\JoinColumn(name: 'library_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Library $library;

    /** The name of the folder, compared byte by byte as the disk does: the default collation ignores case and accents */
    #[ORM\Column(length: 255, options: ['collation' => 'utf8mb4_bin'])]
    private string $path;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 20, enumType: ReadingMode::class, options: ['default' => ReadingMode::Automatic])]
    private ReadingMode $readingMode = ReadingMode::Automatic;

    #[ORM\Column(length: 20, enumType: ReadingDirection::class, options: ['default' => ReadingDirection::Automatic])]
    private ReadingDirection $readingDirection = ReadingDirection::Automatic;

    /** Null: as the library */
    #[ORM\Column(length: 20, nullable: true, enumType: PlainNumber::class)]
    private ?PlainNumber $plainNumber = null;

    /** The web page an admin says the files come from */
    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $originalUrl = null;

    /** Who translated it, as an admin writes it */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $translationGroup = null;

    #[ORM\Column(length: 20, enumType: DiskState::class, options: ['default' => DiskState::Present])]
    private DiskState $state = DiskState::Present;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $created;

    /** When the last scan that found a new part ran */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $updated;

    /** The series on MangaBaka, null when this one is not matched with any */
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

    public function getLibrary(): Library
    {
        return $this->library;
    }

    public function getLibraryId(): ?int
    {
        return $this->library->getId();
    }

    /**
     * The series goes on with another folder, which may be in another library.
     */
    public function relink(Library $library, string $path): static
    {
        $this->library = $library;
        $this->path = $path;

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

    /**
     * The mode of the series, or of its library when it has none. "Automatic" when neither has one.
     */
    public function resolveReadingMode(): ReadingMode
    {
        return $this->readingMode === ReadingMode::Automatic ? $this->library->getReadingMode() : $this->readingMode;
    }

    public function getReadingDirection(): ReadingDirection
    {
        return $this->readingDirection;
    }

    public function setReadingDirection(ReadingDirection $readingDirection): static
    {
        $this->readingDirection = $readingDirection;

        return $this;
    }

    /**
     * The direction of the series, or of its library when it has none. "Automatic" when neither has one.
     */
    public function resolveReadingDirection(): ReadingDirection
    {
        return $this->readingDirection === ReadingDirection::Automatic ? $this->library->getReadingDirection() : $this->readingDirection;
    }

    public function getPlainNumber(): ?PlainNumber
    {
        return $this->plainNumber;
    }

    public function setPlainNumber(?PlainNumber $plainNumber): static
    {
        $this->plainNumber = $plainNumber;

        return $this;
    }

    public function resolvePlainNumber(): PlainNumber
    {
        return $this->plainNumber ?? $this->library->getPlainNumber();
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

    public function getState(): DiskState
    {
        return $this->state;
    }

    public function setState(DiskState $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function isPresent(): bool
    {
        return $this->state === DiskState::Present;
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
     * Another match drops the releases: they are the volumes of the old one.
     */
    public function setMangabakaId(?int $id): static
    {
        if ($id !== $this->mangabakaId) {
            $this->mangabakaId = $id;
            $this->releases = null;
            $this->releasesChecked = null;
        }

        return $this;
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
}
