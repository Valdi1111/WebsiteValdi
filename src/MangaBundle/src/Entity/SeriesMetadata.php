<?php

namespace App\MangaBundle\Entity;

use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What a series is about, from MangaBaka or written by an admin, and its cover. The series of MangaBaka it is matched
 * with is Series::getMangabakaId().
 *
 * Mapped only from this side: an inverse one-to-one on Series would be loaded with every series of the lists.
 */
#[ORM\Table(name: 'manga_series_metadata')]
#[ORM\Entity(repositoryClass: SeriesMetadataRepository::class)]
class SeriesMetadata
{
    use MetadataFieldsTrait;

    /** The ones that can be locked. The title is the one of Series */
    public const array FIELDS = ['title', 'description', 'authors', 'artists', 'genres', 'status', 'year', 'cover'];

    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Series::class)]
    #[ORM\JoinColumn(name: 'series_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Series $series;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $authors = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $artists = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $genres = [];

    #[ORM\Column(length: 20, nullable: true, enumType: MetadataStatus::class)]
    private ?MetadataStatus $status = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $year = null;

    /** "manga", "manhwa", "manhua"... */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $type = null;

    #[ORM\Column(nullable: true)]
    private ?int $totalChapters = null;

    /** Null as long as the series goes on */
    #[ORM\Column(nullable: true)]
    private ?int $totalVolumes = null;

    /** From 0 to 100 */
    #[ORM\Column(nullable: true)]
    private ?float $rating = null;

    /** The title MangaBaka gave last: when the series still has it, it follows the next one */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $providerTitle = null;

    /** The cover of the series on MangaBaka (CoverAddress), also when the series has another one */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $providerCover = null;

    /** An admin set the match, or removed it: the automatic one never changes it */
    #[ORM\Column(options: ['default' => false])]
    private bool $matchManual = false;

    /** When the automatic match looked for the series, or an admin set it: a scan does not look for it again */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $matchTried = null;

    public function __construct(Series $series)
    {
        $this->series = $series;
    }

    public function getSeries(): Series
    {
        return $this->series;
    }

    public function getCoverFolder(): string
    {
        return 'series/' . $this->series->getId();
    }

    /**
     * What MangaBaka says, or null when the series is no longer matched. The locked fields stay. The title and the cover
     * are of MetadataUpdater.
     */
    public function fill(?MetadataSeries $data, ?\DateTimeImmutable $fetched = null): static
    {
        $this->description = $this->isLocked('description') ? $this->description : $data?->description;
        $this->authors = $this->isLocked('authors') ? $this->authors : $data->authors ?? [];
        $this->artists = $this->isLocked('artists') ? $this->artists : $data->artists ?? [];
        $this->genres = $this->isLocked('genres') ? $this->genres : $data->genres ?? [];
        $this->status = $this->isLocked('status') ? $this->status : $data?->status;
        $this->year = $this->isLocked('year') ? $this->year : $data?->year;
        $this->type = $data?->type;
        $this->totalChapters = $data?->totalChapters;
        $this->totalVolumes = $data?->totalVolumes;
        $this->rating = $data?->rating;
        $this->providerTitle = $data?->title;
        $this->providerCover = $data?->cover;
        $this->fetched = $fetched;

        return $this;
    }

    /**
     * What an admin writes. The fields that change are locked.
     *
     * @param list<string> $authors
     * @param list<string> $artists
     * @param list<string> $genres
     */
    public function edit(?string $description, array $authors, array $artists, array $genres, ?MetadataStatus $status, ?int $year): static
    {
        foreach (compact('description', 'authors', 'artists', 'genres', 'status', 'year') as $field => $value) {
            if ($this->$field !== $value) {
                $this->$field = $value;
                $this->lock($field);
            }
        }

        return $this;
    }

    /**
     * Whether it says nothing of the series, and holds no lock.
     */
    public function isEmpty(): bool
    {
        return $this->fetched === null
            && $this->lockedFields === []
            && [$this->description, $this->authors, $this->artists, $this->genres, $this->status, $this->year] === [null, [], [], [], null, null];
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return list<string>
     */
    public function getAuthors(): array
    {
        return $this->authors;
    }

    /**
     * @return list<string>
     */
    public function getArtists(): array
    {
        return $this->artists;
    }

    /**
     * @return list<string>
     */
    public function getGenres(): array
    {
        return $this->genres;
    }

    public function getStatus(): ?MetadataStatus
    {
        return $this->status;
    }

    public function getYear(): ?int
    {
        return $this->year;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function getTotalChapters(): ?int
    {
        return $this->totalChapters;
    }

    public function getTotalVolumes(): ?int
    {
        return $this->totalVolumes;
    }

    public function getRating(): ?float
    {
        return $this->rating;
    }

    public function getProviderTitle(): ?string
    {
        return $this->providerTitle;
    }

    public function getProviderCover(): ?string
    {
        return $this->providerCover;
    }

    public function isMatchManual(): bool
    {
        return $this->matchManual;
    }

    public function getMatchTried(): ?\DateTimeImmutable
    {
        return $this->matchTried;
    }

    public function setMatch(bool $manual, \DateTimeImmutable $tried): static
    {
        $this->matchManual = $manual;
        $this->matchTried = $tried;

        return $this;
    }
}
