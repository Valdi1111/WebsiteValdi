<?php

namespace App\MangaBundle\Entity;

use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A volume or a chapter of a series: an archive or a folder of images.
 */
#[ORM\Index(name: 'FK_manga_part_series', columns: ['series_id'])]
#[ORM\UniqueConstraint(name: 'IDX_manga_part_series_path', columns: ['series_id', 'path'])]
#[ORM\Table(name: 'manga_part')]
#[ORM\Entity(repositoryClass: PartRepository::class)]
class Part
{
    public const int MAX_PATH = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Series::class)]
    #[ORM\JoinColumn(name: 'series_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Series $series;

    /**
     * Below the folder of the series ("Season 1/Chapter 2.zip"), empty when the folder of the series is itself the
     * part. Compared byte by byte, as Series::$path.
     */
    #[ORM\Column(length: self::MAX_PATH, options: ['collation' => 'utf8mb4_bin'])]
    private string $path;

    #[ORM\Column(length: 20, enumType: PartType::class)]
    private PartType $type;

    #[ORM\Column(length: 20, enumType: PartKind::class)]
    private PartKind $kind = PartKind::Chapter;

    #[ORM\Column(nullable: true)]
    private ?float $number = null;

    /** The place in the series, from 1 without holes, given by PartOrder: the missing parts are last. It means nothing for an ignored one */
    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    /** The place an admin chose, null for the automatic order */
    #[ORM\Column(nullable: true)]
    private ?int $fixedPosition = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $pageCount = 0;

    /** Bytes of the archive, or of the pages of the folder */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $size = 0;

    /** Unix time of the last change of the archive or of the folder: with the size, it tells the next scan what to read */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $modified = 0;

    /** Why it cannot be read */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(length: 20, enumType: DiskState::class, options: ['default' => DiskState::Present])]
    private DiskState $state = DiskState::Present;

    /** Not for what an admin leaves out, such as the notes of the author: it is read as the others, and is in no count */
    #[ORM\Column(options: ['default' => true])]
    private bool $counted = true;

    /**
     * The fields an admin corrected, which nothing changes by itself. Null for none
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $lockedFields = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $created;

    public function __construct(Series $series, string $path, PartType $type)
    {
        $this->series = $series;
        $this->path = $path;
        $this->type = $type;
        $this->created = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSeries(): Series
    {
        return $this->series;
    }

    public function setSeries(Series $series): static
    {
        $this->series = $series;

        return $this;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * The part goes on with another file or folder.
     */
    public function relink(string $path, PartType $type): static
    {
        $this->path = $path;
        $this->type = $type;

        return $this;
    }

    /**
     * The name of the folder, or of the file without its extension.
     */
    public function getName(): string
    {
        return match (true) {
            $this->path === '' => $this->series->getPath(),
            $this->type === PartType::Folder => basename($this->path),
            default => pathinfo($this->path, PATHINFO_FILENAME),
        };
    }

    /**
     * The folder it is in, below the one of the series: empty right inside it.
     */
    public function getFolder(): string
    {
        return str_contains($this->path, '/') ? dirname($this->path) : '';
    }

    public function getType(): PartType
    {
        return $this->type;
    }

    public function getKind(): PartKind
    {
        return $this->kind;
    }

    public function setKind(PartKind $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function getNumber(): ?float
    {
        return $this->number;
    }

    public function setNumber(?float $number): static
    {
        $this->number = $number;

        return $this;
    }

    /**
     * "Volume 2", "Chapter 12.5", or its name when it has no number.
     */
    public function getLabel(): string
    {
        return $this->number === null ? $this->getName() : ucfirst($this->kind->value) . ' ' . $this->number;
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

    public function getFixedPosition(): ?int
    {
        return $this->fixedPosition;
    }

    public function setFixedPosition(?int $fixedPosition): static
    {
        $this->fixedPosition = $fixedPosition;

        return $this;
    }

    public function getPageCount(): int
    {
        return $this->pageCount;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getModified(): int
    {
        return $this->modified;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * What a scan read from the disk.
     */
    public function setContent(int $pageCount, int $size, int $modified, ?string $error = null): static
    {
        $this->pageCount = $pageCount;
        $this->size = $size;
        $this->modified = $modified;
        $this->error = $error;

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

    public function isCounted(): bool
    {
        return $this->counted;
    }

    public function setCounted(bool $counted): static
    {
        $this->counted = $counted;

        return $this;
    }

    /**
     * A .cbr that is really a RAR archive: it can be read once it is a .cbz.
     */
    public function isConvertible(): bool
    {
        return $this->isPresent() && $this->error === ArchivePages::RAR;
    }

    public function isLocked(string $field): bool
    {
        return in_array($field, $this->lockedFields ?? [], true);
    }

    /**
     * @return list<string>
     */
    public function getLockedFields(): array
    {
        return $this->lockedFields ?? [];
    }

    /**
     * @param array<string> $fields all of them: the others are unlocked
     */
    public function setLockedFields(array $fields): static
    {
        $this->lockedFields = array_values(array_unique($fields)) ?: null;

        return $this;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
