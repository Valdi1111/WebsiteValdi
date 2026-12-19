<?php

namespace App\ElementagamesBundle\Entity;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\GamesBundle\Model\Pull\PullOrigin;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One gacha ("Revelation") history record of a Silver Palace role, imported from a silver-palace-exporter file.
 *
 * Identity: (profile, pool id, pulledAt, groupPosition). The game rows carry no record id and every pull of a 10-pull
 * shares one date, so a record is told apart by its position among the records of the same second: 0 is the most
 * recent one (the file lists them newest first). The profile is deleted with its pulls (ON DELETE CASCADE).
 */
#[ORM\UniqueConstraint(name: 'IDX_elementagames_pull_identity', columns: ['elementagames_game_profile_id', 'pool_id', 'pulled_at', 'group_position'])]
#[ORM\Index(name: 'FK_elementagames_pull_game_profile', columns: ['elementagames_game_profile_id'])]
#[ORM\Index(name: 'IDX_elementagames_pull_profile_pool_pulled_at', columns: ['elementagames_game_profile_id', 'pool_id', 'pulled_at'])]
#[ORM\Index(name: 'IDX_elementagames_pull_profile_rarity', columns: ['elementagames_game_profile_id', 'rarity'])]
#[ORM\Table(name: 'elementagames_pull')]
#[ORM\Entity(repositoryClass: ElementagamesPullRepository::class)]
class ElementagamesPull
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ElementagamesGameProfile::class)]
    #[ORM\JoinColumn(name: 'elementagames_game_profile_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?ElementagamesGameProfile $gameProfile = null;

    /**
     * Banner (pool) id of the export, e.g. "1001", or "unknown" when the exporter could not tell it.
     */
    #[ORM\Column(length: 32)]
    private ?string $poolId = null;

    /**
     * Name of the banner of the record (its pool_type_name), e.g. "Standard Repertoire".
     */
    #[ORM\Column(length: 128, nullable: true)]
    private ?string $bannerName = null;

    /**
     * Game server time, stored exactly as exported (see WallClockDateTimeImmutableType).
     */
    #[ORM\Column(type: WallClockDateTimeImmutableType::NAME)]
    private ?\DateTimeImmutable $pulledAt = null;

    /**
     * Index among the records of the same second, 0 = most recent.
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private ?int $groupPosition = null;

    #[ORM\Column(length: 128)]
    private ?string $itemName = null;

    /**
     * item_type_name of the game row (e.g. "Character"), as exported.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $itemType = null;

    /**
     * Raw level of the game row: 0 = 3★, 1 = 4★, 2 = 4★ rate-up, 3 = 5★, 4 = 5★ rate-up.
     */
    #[ORM\Column(type: Types::SMALLINT)]
    private ?int $level = null;

    /** 5, 4 or 3 (stars), derived from the level */
    #[ORM\Column(type: Types::SMALLINT)]
    private ?int $rarity = null;

    /**
     * Rate-up flag derived from the level: true for levels 2 and 4, false for 1 and 3, null for 0. Whether a false
     * means a lost rate-up depends on the banner (see SilverPalacePullStatsCalculator).
     */
    #[ORM\Column(nullable: true)]
    private ?bool $isUp = null;

    #[ORM\Column(length: 16, enumType: PullOrigin::class, options: ['default' => 'recorded'])]
    private PullOrigin $origin = PullOrigin::Recorded;

    /** Version of the exporter that wrote the record (silver-palace-exporter "exporter_version") */
    #[ORM\Column(length: 16)]
    private ?string $exporterVersion = null;

    /**
     * The game row as exported (extra keys included): the game keeps only about 6 months of history, so it is the
     * only copy of the fields this version does not read.
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $rawPayload = null;

    /** When the row was inserted or last rewritten by an import */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $importedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGameProfile(): ?ElementagamesGameProfile
    {
        return $this->gameProfile;
    }

    public function setGameProfile(?ElementagamesGameProfile $gameProfile): static
    {
        $this->gameProfile = $gameProfile;

        return $this;
    }

    public function getPoolId(): ?string
    {
        return $this->poolId;
    }

    public function setPoolId(string $poolId): static
    {
        $this->poolId = $poolId;

        return $this;
    }

    public function getBannerName(): ?string
    {
        return $this->bannerName;
    }

    public function setBannerName(?string $bannerName): static
    {
        $this->bannerName = $bannerName;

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

    public function getItemName(): ?string
    {
        return $this->itemName;
    }

    public function setItemName(string $itemName): static
    {
        $this->itemName = $itemName;

        return $this;
    }

    public function getItemType(): ?string
    {
        return $this->itemType;
    }

    public function setItemType(?string $itemType): static
    {
        $this->itemType = $itemType;

        return $this;
    }

    public function getLevel(): ?int
    {
        return $this->level;
    }

    public function setLevel(int $level): static
    {
        $this->level = $level;

        return $this;
    }

    public function getRarity(): ?int
    {
        return $this->rarity;
    }

    public function setRarity(int $rarity): static
    {
        $this->rarity = $rarity;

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

    public function getOrigin(): PullOrigin
    {
        return $this->origin;
    }

    public function setOrigin(PullOrigin $origin): static
    {
        $this->origin = $origin;

        return $this;
    }

    public function getExporterVersion(): ?string
    {
        return $this->exporterVersion;
    }

    public function setExporterVersion(string $exporterVersion): static
    {
        $this->exporterVersion = $exporterVersion;

        return $this;
    }

    public function getRawPayload(): ?array
    {
        return $this->rawPayload;
    }

    public function setRawPayload(?array $rawPayload): static
    {
        $this->rawPayload = $rawPayload;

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
