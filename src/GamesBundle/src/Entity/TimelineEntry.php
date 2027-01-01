<?php

namespace App\GamesBundle\Entity;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Repository\TimelineEntryRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\String\TruncateMode;

use function Symfony\Component\String\u;

/**
 * An event or a banner of a game, the same for every user. TimelineUpdater writes it from the readers of the providers.
 */
#[ORM\Table(name: 'games_timeline_entry')]
#[ORM\UniqueConstraint(name: 'UNIQ_games_timeline_entry', columns: ['game', 'kind', 'source_key', 'region'])]
#[ORM\Entity(repositoryClass: TimelineEntryRepository::class)]
class TimelineEntry
{
    private const int DESCRIPTION_LENGTH = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Slug of the game (GameDescriptor) */
    #[ORM\Column(length: 16)]
    private string $game;

    #[ORM\Column(length: 8)]
    private TimelineKind $kind;

    #[ORM\Column(length: 190)]
    private string $sourceKey;

    #[ORM\Column(length: 16)]
    private string $region;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $category;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $label;

    #[ORM\Embedded(columnPrefix: 'start_')]
    private TimelineDate $start;

    #[ORM\Embedded(columnPrefix: 'end_')]
    private TimelineDate $end;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $imageUrl;

    #[ORM\Column(length: self::DESCRIPTION_LENGTH, nullable: true)]
    private ?string $description;

    /** @var list<array{item_id: ?string, name: string}>|null */
    #[ORM\Column(nullable: true)]
    private ?array $featured;

    public function __construct(string $game, TimelineItem $item)
    {
        $this->game = $game;
        $this->kind = $item->kind;
        $this->sourceKey = $item->key;
        $this->region = $item->region;
        $this->update($item);
    }

    /**
     * What a source can correct after the first reading.
     */
    public function update(TimelineItem $item): void
    {
        $this->name = mb_substr($item->name, 0, 255);
        $this->category = $item->category;
        $this->label = $item->label !== null ? mb_substr($item->label, 0, 100) : null;
        $this->start = $item->start;
        $this->end = $item->end;
        $this->imageUrl = $item->imageUrl;
        $this->description = $item->description !== null ? (string) u($item->description)->truncate(self::DESCRIPTION_LENGTH, '…', TruncateMode::WordBefore) : null;
        $this->featured = $item->featured ?: null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGame(): string
    {
        return $this->game;
    }

    public function getKind(): TimelineKind
    {
        return $this->kind;
    }

    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    public function getRegion(): string
    {
        return $this->region;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getStart(): TimelineDate
    {
        return $this->start;
    }

    public function getEnd(): TimelineDate
    {
        return $this->end;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return list<array{item_id: ?string, name: string}>
     */
    public function getFeatured(): array
    {
        return $this->featured ?? [];
    }
}
