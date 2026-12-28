<?php

namespace App\MangaBundle\Entity;

use App\CoreBundle\Model\Library\LibraryInterface;
use App\MangaBundle\Model\LibraryContent;
use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\LibraryRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A folder of the server with one folder per series.
 */
#[ORM\UniqueConstraint(name: 'IDX_manga_library_name', columns: ['name'])]
#[ORM\UniqueConstraint(name: 'IDX_manga_library_base_path', columns: ['base_path'])]
#[ORM\Table(name: 'manga_library')]
#[ORM\Entity(repositoryClass: LibraryRepository::class)]
class Library implements LibraryInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 255)]
    private string $basePath;

    #[ORM\Column(length: 20, enumType: LibraryContent::class, options: ['default' => LibraryContent::Mixed])]
    private LibraryContent $content = LibraryContent::Mixed;

    /** Of its series that have none of their own */
    #[ORM\Column(length: 20, enumType: ReadingMode::class, options: ['default' => ReadingMode::Automatic])]
    private ReadingMode $readingMode = ReadingMode::Automatic;

    /** Of its series that have none of their own */
    #[ORM\Column(length: 20, enumType: ReadingDirection::class, options: ['default' => ReadingDirection::Automatic])]
    private ReadingDirection $readingDirection = ReadingDirection::Automatic;

    /** Of its series that have none of their own */
    #[ORM\Column(length: 20, enumType: PlainNumber::class, options: ['default' => PlainNumber::Automatic])]
    private PlainNumber $plainNumber = PlainNumber::Automatic;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $created;

    public function __construct(string $name, string $basePath)
    {
        $this->name = $name;
        $this->basePath = $basePath;
        $this->created = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getBasePath(): string
    {
        return $this->basePath;
    }

    public function getContent(): LibraryContent
    {
        return $this->content;
    }

    public function setContent(LibraryContent $content): static
    {
        $this->content = $content;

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

    public function getReadingDirection(): ReadingDirection
    {
        return $this->readingDirection;
    }

    public function setReadingDirection(ReadingDirection $readingDirection): static
    {
        $this->readingDirection = $readingDirection;

        return $this;
    }

    public function getPlainNumber(): PlainNumber
    {
        return $this->plainNumber;
    }

    public function setPlainNumber(PlainNumber $plainNumber): static
    {
        $this->plainNumber = $plainNumber;

        return $this;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
