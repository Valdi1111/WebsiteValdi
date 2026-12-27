<?php

namespace App\KurogamesBundle\Entity;

use App\GamesBundle\Model\Game\PullsImportTrait;
use App\GamesBundle\Model\Game\PullsReminderProfileInterface;
use App\KurogamesBundle\KurogamesBundle;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Game role of a Kuro Games account, one per server region (from the launcher role list "queryPlayerInfo").
 */
#[ORM\Index(name: 'IDX_game_id_game_uid', columns: ['game_id', 'game_uid'])]
#[ORM\Index(name: 'IDX_game_biz_game_uid', columns: ['game_biz', 'game_uid'])]
#[ORM\Index(name: 'IDX_game_id_kurogames_account', columns: ['game_id', 'kurogames_account_id'])]
#[ORM\Index(name: 'IDX_game_biz_kurogames_account', columns: ['game_biz', 'kurogames_account_id'])]
#[ORM\Index(name: 'FK_kurogames_game_profile_kurogames_account', columns: ['kurogames_account_id'])]
#[ORM\Table(name: 'kurogames_game_profile')]
#[ORM\Entity(repositoryClass: KurogamesGameProfileRepository::class)]
class KurogamesGameProfile implements PullsReminderProfileInterface
{
    use PullsImportTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[Ignore]
    #[ORM\ManyToOne(targetEntity: KurogamesAccount::class, inversedBy: 'gameProfiles')]
    #[ORM\JoinColumn(name: 'kurogames_account_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?KurogamesAccount $account = null;

    #[ORM\Column(options: ['default' => '1'])]
    private ?bool $active = true;

    #[ORM\Column(nullable: true)]
    private ?int $gameId = null;

    #[ORM\Column(length: 50)]
    private ?string $gameBiz = 'wuwa';

    #[ORM\Column(length: 50)]
    private ?string $gameName = 'Wuthering Waves';

    /**
     * Server region, as keyed by the launcher role list (America, Europe, Asia, HMT, SEA).
     */
    #[ORM\Column(length: 50, nullable: true)]
    private ?string $region = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $regionName = null;

    #[ORM\Column(length: 50)]
    private ?string $gameUid = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $nickname = null;

    #[ORM\Column(nullable: true)]
    private ?int $level = null;

    #[ORM\Column(length: 50)]
    private ?string $serverId = null;

    #[ORM\Column(length: 250, nullable: true)]
    private ?string $iconUrl = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $parsedRegion = null;

    /**
     * Region key of kurogames.timezones (not an IANA name): the regional tasks filter the profiles on it.
     */
    #[ORM\Column(length: 50, options: ['default' => 'UTC'])]
    private ?string $parsedTimezone = 'UTC';

    #[ORM\Column(options: ['default' => '0'])]
    private ?bool $staminaCheck = false;

    #[ORM\Column(options: ['default' => '-1'])]
    private ?int $staminaThreshold = -1;

    #[ORM\Column(options: ['default' => '0'])]
    private ?bool $dailiesCheck = false;

    #[ORM\Column(options: ['default' => '0'])]
    private ?bool $weekliesCheck = false;

    /**
     * New redeem codes are only notified: Wuthering Waves has no web redemption.
     */
    #[ORM\Column(options: ['default' => '1'])]
    private ?bool $codeRedeem = true;

    /**
     * @var Collection<int, KurogamesPull>
     */
    #[Ignore]
    #[ORM\OneToMany(targetEntity: KurogamesPull::class, mappedBy: 'gameProfile', cascade: ['persist', 'remove'])]
    private Collection $pulls;

    #[ORM\Column]
    private array $notificationPlatforms = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ['default' => new CurrentTimestamp()])]
    private ?\DateTimeInterface $addedAt = null;

    public function __construct()
    {
        $this->pulls = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): ?KurogamesAccount
    {
        return $this->account;
    }

    public function setAccount(?KurogamesAccount $account): static
    {
        $this->account = $account;

        return $this;
    }

    public function isActive(): ?bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getGameId(): ?int
    {
        return $this->gameId;
    }

    public function setGameId(?int $gameId): static
    {
        $this->gameId = $gameId;

        return $this;
    }

    public function getGameBiz(): ?string
    {
        return $this->gameBiz;
    }

    public function setGameBiz(string $gameBiz): static
    {
        $this->gameBiz = $gameBiz;

        return $this;
    }

    public function getGameName(): ?string
    {
        return $this->gameName;
    }

    public function setGameName(string $gameName): static
    {
        $this->gameName = $gameName;

        return $this;
    }

    public function getRegion(): ?string
    {
        return $this->region;
    }

    public function setRegion(?string $region): static
    {
        $this->region = $region;

        return $this;
    }

    public function getRegionName(): ?string
    {
        return $this->regionName;
    }

    public function setRegionName(?string $regionName): static
    {
        $this->regionName = $regionName;

        return $this;
    }

    public function getGameUid(): ?string
    {
        return $this->gameUid;
    }

    public function setGameUid(string $gameUid): static
    {
        $this->gameUid = $gameUid;

        return $this;
    }

    public function getNickname(): ?string
    {
        return $this->nickname;
    }

    public function setNickname(?string $nickname): static
    {
        $this->nickname = $nickname;

        return $this;
    }

    public function getLevel(): ?int
    {
        return $this->level;
    }

    public function setLevel(?int $level): static
    {
        $this->level = $level;

        return $this;
    }

    public function getServerId(): ?string
    {
        return $this->serverId;
    }

    public function setServerId(string $serverId): static
    {
        $this->serverId = $serverId;

        return $this;
    }

    public function getIconUrl(): ?string
    {
        return $this->iconUrl;
    }

    public function setIconUrl(?string $iconUrl): static
    {
        $this->iconUrl = $iconUrl;

        return $this;
    }

    #[Ignore]
    public function getProviderIconUrl(): ?string
    {
        return null;
    }

    public function getParsedRegion(): ?string
    {
        return $this->parsedRegion ?? $this->region;
    }

    public function setParsedRegion(?string $parsedRegion): static
    {
        $this->parsedRegion = $parsedRegion;

        return $this;
    }

    public function updateParsedRegion(): static
    {
        $this->parsedRegion = $this->region;

        return $this;
    }

    public function getParsedTimezone(): string
    {
        return $this->parsedTimezone ?? 'UTC';
    }

    public function setParsedTimezone(string $parsedTimezone): static
    {
        $this->parsedTimezone = $parsedTimezone;

        return $this;
    }

    /**
     * The timezone key is the region itself when it is a known server region, "UTC" otherwise (such a profile
     * is left out of the regional tasks).
     */
    public function updateParsedTimezone(): static
    {
        $this->parsedTimezone = \array_key_exists((string) $this->region, KurogamesBundle::DEFAULT_TIMEZONES) ? (string) $this->region : 'UTC';

        return $this;
    }

    public function isStaminaCheck(): ?bool
    {
        return $this->staminaCheck;
    }

    public function setStaminaCheck(bool $staminaCheck): static
    {
        $this->staminaCheck = $staminaCheck;

        return $this;
    }

    public function getStaminaThreshold(): int
    {
        return $this->staminaThreshold ?? -1;
    }

    public function setStaminaThreshold(int $staminaThreshold): static
    {
        $this->staminaThreshold = $staminaThreshold;

        return $this;
    }

    public function isDailiesCheck(): ?bool
    {
        return $this->dailiesCheck;
    }

    public function setDailiesCheck(bool $dailiesCheck): static
    {
        $this->dailiesCheck = $dailiesCheck;

        return $this;
    }

    public function isWeekliesCheck(): ?bool
    {
        return $this->weekliesCheck;
    }

    public function setWeekliesCheck(bool $weekliesCheck): static
    {
        $this->weekliesCheck = $weekliesCheck;

        return $this;
    }

    public function isCodeRedeem(): ?bool
    {
        return $this->codeRedeem;
    }

    public function setCodeRedeem(bool $codeRedeem): static
    {
        $this->codeRedeem = $codeRedeem;

        return $this;
    }

    public function getNotificationPlatforms(): array
    {
        return $this->notificationPlatforms;
    }

    public function setNotificationPlatforms(array $notificationPlatforms): static
    {
        $this->notificationPlatforms = $notificationPlatforms;

        return $this;
    }

    public function getAddedAt(): ?\DateTimeInterface
    {
        return $this->addedAt;
    }

    /**
     * @return Collection<int, KurogamesPull>
     */
    public function getPulls(): Collection
    {
        return $this->pulls;
    }

    public function addPull(KurogamesPull $pull): static
    {
        if (!$this->pulls->contains($pull)) {
            $this->pulls->add($pull);
            $pull->setGameProfile($this);
        }

        return $this;
    }

    public function removePull(KurogamesPull $pull): static
    {
        if ($this->pulls->removeElement($pull)) {
            if ($pull->getGameProfile() === $this) {
                $pull->setGameProfile(null);
            }
        }

        return $this;
    }
}
