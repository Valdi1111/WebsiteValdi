<?php

namespace App\KurogamesBundle\Entity;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One convene record of a game profile.
 *
 * The convene API returns no record id, and the records of a 10-pull share their time: the identity is
 * (profile, cardPoolType, pulledAt, groupPosition), position 0 being the most recent record of the second.
 *
 * Rows created by the missing pulls feature (manual S and filler rows) always use a negative groupPosition:
 * imported records are always >= 0, so an import never meets them on its identity. Filler rows have no
 * resource id, the "unknown" resource type and rarity 0.
 */
#[ORM\UniqueConstraint(name: 'IDX_kurogames_pull_identity', columns: ['kurogames_game_profile_id', 'card_pool_type', 'pulled_at', 'group_position'])]
#[ORM\Index(name: 'FK_kurogames_pull_game_profile', columns: ['kurogames_game_profile_id'])]
#[ORM\Index(name: 'IDX_kurogames_pull_profile_pool_pulled_at', columns: ['kurogames_game_profile_id', 'card_pool_type', 'pulled_at'])]
#[ORM\Index(name: 'IDX_kurogames_pull_profile_rarity', columns: ['kurogames_game_profile_id', 'rarity'])]
#[ORM\Table(name: 'kurogames_pull')]
#[ORM\Entity(repositoryClass: KurogamesPullRepository::class)]
class KurogamesPull
{
    public const string RESOURCE_TYPE_RESONATOR = 'resonator';
    public const string RESOURCE_TYPE_WEAPON = 'weapon';
    /** Filler rows, and records whose type could not be told from the catalog nor from the localized text */
    public const string RESOURCE_TYPE_UNKNOWN = 'unknown';

    /** Convene record API (pasted history URL) */
    public const string SOURCE_GAME = 'game';
    /** wuwatracker.com export file */
    public const string SOURCE_WUWATRACKER = 'wuwatracker';
    /** Manual and filler rows of the missing pulls feature */
    public const string SOURCE_MANUAL = 'manual';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: KurogamesGameProfile::class, inversedBy: 'pulls')]
    #[ORM\JoinColumn(name: 'kurogames_game_profile_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?KurogamesGameProfile $gameProfile = null;

    /**
     * Banner type requested from the API (1-13). The "cardPoolType" text of the records is localized and
     * sometimes wrong, so it is never stored.
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private ?int $cardPoolType = null;

    /**
     * Server time of the record, stored exactly as returned (see WallClockDateTimeImmutableType).
     */
    #[ORM\Column(type: WallClockDateTimeImmutableType::NAME)]
    private ?\DateTimeImmutable $pulledAt = null;

    /**
     * Index among the records sharing the same second, 0 = most recent (negative for manual and filler rows).
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private ?int $groupPosition = null;

    /**
     * Game id of the resonator or weapon (null for filler rows).
     */
    #[ORM\Column(nullable: true)]
    private ?int $resourceId = null;

    #[ORM\Column(length: 16)]
    private ?string $resourceType = null;

    #[ORM\Column(length: 128)]
    private ?string $name = null;

    /**
     * 3, 4 or 5 (0 for filler rows).
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $rarity = null;

    #[ORM\Column(length: 16, enumType: PullOrigin::class, options: ['default' => 'recorded'])]
    private PullOrigin $origin = PullOrigin::Recorded;

    /**
     * Real pity declared by the user (S rows only, always set on manual rows). Never read by the pity
     * statistics: it only tells the realign step how many filler rows the window needs.
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $declaredPity = null;

    /** Whether an S was the rate-up item, when a source says so (null = unknown, never "lost") */
    #[ORM\Column(nullable: true)]
    private ?bool $isUp = null;

    #[ORM\Column(length: 16)]
    private ?string $source = self::SOURCE_GAME;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $importedAt;

    public function __construct()
    {
        $this->importedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGameProfile(): ?KurogamesGameProfile
    {
        return $this->gameProfile;
    }

    public function setGameProfile(?KurogamesGameProfile $gameProfile): static
    {
        $this->gameProfile = $gameProfile;

        return $this;
    }

    public function getCardPoolType(): ?int
    {
        return $this->cardPoolType;
    }

    public function setCardPoolType(int $cardPoolType): static
    {
        $this->cardPoolType = $cardPoolType;

        return $this;
    }

    public function getPulledAt(): ?\DateTimeImmutable
    {
        return $this->pulledAt;
    }

    public function setPulledAt(\DateTimeImmutable $pulledAt): static
    {
        $this->pulledAt = $pulledAt;

        return $this;
    }

    public function getGroupPosition(): ?int
    {
        return $this->groupPosition;
    }

    public function setGroupPosition(int $groupPosition): static
    {
        $this->groupPosition = $groupPosition;

        return $this;
    }

    public function getResourceId(): ?int
    {
        return $this->resourceId;
    }

    public function setResourceId(?int $resourceId): static
    {
        $this->resourceId = $resourceId;

        return $this;
    }

    public function getResourceType(): ?string
    {
        return $this->resourceType;
    }

    public function setResourceType(string $resourceType): static
    {
        $this->resourceType = $resourceType;

        return $this;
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

    public function getRarity(): ?int
    {
        return $this->rarity;
    }

    public function setRarity(?int $rarity): static
    {
        $this->rarity = $rarity;

        return $this;
    }

    public function getOrigin(): PullOrigin
    {
        return $this->origin;
    }

    public function setOrigin(PullOrigin $origin): static
    {
        $this->origin = $origin;

        return $this;
    }

    public function getDeclaredPity(): ?int
    {
        return $this->declaredPity;
    }

    public function setDeclaredPity(?int $declaredPity): static
    {
        $this->declaredPity = $declaredPity;

        return $this;
    }

    public function isUp(): ?bool
    {
        return $this->isUp;
    }

    public function setIsUp(?bool $isUp): static
    {
        $this->isUp = $isUp;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getImportedAt(): ?\DateTimeImmutable
    {
        return $this->importedAt;
    }

    public function setImportedAt(\DateTimeImmutable $importedAt): static
    {
        $this->importedAt = $importedAt;

        return $this;
    }
}
