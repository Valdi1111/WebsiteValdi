<?php

namespace App\MangaBundle\Entity;

use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A manga or a manhwa: a folder right inside the manga folder.
 */
#[ORM\UniqueConstraint(name: 'IDX_manga_series_path', columns: ['path'])]
#[ORM\Table(name: 'manga_series')]
#[ORM\Entity(repositoryClass: SeriesRepository::class)]
class Series
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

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

    public function __construct(string $path)
    {
        $this->path = $path;
        $this->title = $path;
        $this->created = new \DateTimeImmutable();
        $this->updated = $this->created;
    }

    public function getId(): ?int
    {
        return $this->id;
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
}
