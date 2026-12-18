<?php

namespace App\KurogamesBundle\Entity;

use App\CoreBundle\Doctrine\EncryptedTextType;
use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\GameAccountInterface;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Kuro Games account, authenticated through the launcher SDK (email + password login, then tokens only).
 *
 * The password is never stored: the long-lived auto token renews the 72-hour access token, and rotates at every
 * renewal (see KurogamesSessionService).
 */
#[ORM\Index(name: 'FK_kurogames_account_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'IDX_kurogames_account_user_uid', columns: ['user_id', 'account_uid'])]
#[ORM\Table(name: 'kurogames_account')]
#[ORM\Entity(repositoryClass: KurogamesAccountRepository::class)]
class KurogamesAccount implements GameAccountInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[Ignore]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    /**
     * Kuro account id ("cuid" of the login): deduplication key (unique per user), checked again at re-login.
     */
    #[Ignore]
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $accountUid = null;

    /**
     * Only kept to prefill the re-login form: the SDK uses the tokens after the login.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    /**
     * Long-lived token of "auto.lg": each renewal returns a new one and invalidates this one at once.
     */
    #[Ignore]
    #[ORM\Column(type: EncryptedTextType::NAME)]
    private ?string $autoToken = null;

    /**
     * Token of "oauth/code/generate.lg", valid 72 hours.
     */
    #[Ignore]
    #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
    private ?string $accessToken = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tokenExpiresAt = null;

    /**
     * Uppercase UUID sent as "deviceNum" with every SDK call, fixed per account. Not a secret.
     */
    #[Ignore]
    #[ORM\Column(length: 36)]
    private ?string $deviceNum = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ['default' => new CurrentTimestamp()])]
    private ?\DateTimeInterface $addedAt = null;

    /**
     * Last successful login or token renewal.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastTokenRefreshedAt = null;

    /**
     * Kuro refused the auto token: the user must log in again.
     */
    #[ORM\Column(options: ['default' => '0'])]
    private ?bool $tokenRefreshFailed = false;

    /**
     * @var Collection<int, KurogamesGameProfile>
     */
    #[ORM\OneToMany(targetEntity: KurogamesGameProfile::class, mappedBy: 'account', cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['id' => \SortDirection::Ascending])]
    private Collection $gameProfiles;

    public function __construct()
    {
        $this->gameProfiles = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getAccountUid(): ?string
    {
        return $this->accountUid;
    }

    public function setAccountUid(?string $accountUid): static
    {
        $this->accountUid = null !== $accountUid && '' !== trim($accountUid) ? trim($accountUid) : null;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getAutoToken(): ?string
    {
        return $this->autoToken;
    }

    public function setAutoToken(#[\SensitiveParameter] string $autoToken): static
    {
        $this->autoToken = $autoToken;

        return $this;
    }

    public function getAccessToken(): ?string
    {
        return $this->accessToken;
    }

    public function setAccessToken(#[\SensitiveParameter] ?string $accessToken): static
    {
        $this->accessToken = $accessToken;

        return $this;
    }

    public function getTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->tokenExpiresAt;
    }

    public function setTokenExpiresAt(?\DateTimeImmutable $tokenExpiresAt): static
    {
        $this->tokenExpiresAt = $tokenExpiresAt;

        return $this;
    }

    /**
     * Whether the access token is still valid at the given instant.
     */
    public function hasAccessTokenValidAt(\DateTimeInterface $at): bool
    {
        return null !== $this->accessToken && '' !== $this->accessToken
            && null !== $this->tokenExpiresAt && $this->tokenExpiresAt > $at;
    }

    public function getDeviceNum(): ?string
    {
        return $this->deviceNum;
    }

    public function setDeviceNum(string $deviceNum): static
    {
        $this->deviceNum = $deviceNum;

        return $this;
    }

    public function getAddedAt(): ?\DateTimeInterface
    {
        return $this->addedAt;
    }

    public function getLastTokenRefreshedAt(): ?\DateTimeImmutable
    {
        return $this->lastTokenRefreshedAt;
    }

    public function setLastTokenRefreshedAt(?\DateTimeImmutable $lastTokenRefreshedAt): static
    {
        $this->lastTokenRefreshedAt = $lastTokenRefreshedAt;

        return $this;
    }

    public function isTokenRefreshFailed(): ?bool
    {
        return $this->tokenRefreshFailed;
    }

    public function setTokenRefreshFailed(bool $tokenRefreshFailed): static
    {
        $this->tokenRefreshFailed = $tokenRefreshFailed;

        return $this;
    }

    /**
     * @return Collection<int, KurogamesGameProfile>
     */
    public function getGameProfiles(): Collection
    {
        return $this->gameProfiles;
    }

    public function addGameProfile(KurogamesGameProfile $gameProfile): static
    {
        if (!$this->gameProfiles->contains($gameProfile)) {
            $this->gameProfiles->add($gameProfile);
            $gameProfile->setAccount($this);
        }

        return $this;
    }

    public function removeGameProfile(KurogamesGameProfile $gameProfile): static
    {
        if ($this->gameProfiles->removeElement($gameProfile)) {
            if ($gameProfile->getAccount() === $this) {
                $gameProfile->setAccount(null);
            }
        }

        return $this;
    }
}
