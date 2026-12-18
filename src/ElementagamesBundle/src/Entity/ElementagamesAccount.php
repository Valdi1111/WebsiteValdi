<?php

namespace App\ElementagamesBundle\Entity;

use App\CoreBundle\Doctrine\EncryptedTextType;
use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\GamesBundle\Model\Game\GameAccountInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Elementa Games passport account, signed in through the web login SDK (email + password).
 *
 * The session is the pair channelToken + heiToken, valid 30 days and bound to the device id (udid) of the login:
 * a new login from the same udid replaces the channelToken and invalidates the previous one.
 */
#[ORM\Index(name: 'FK_elementagames_account_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'IDX_elementagames_account_user_account_uid', columns: ['user_id', 'account_uid'])]
#[ORM\Table(name: 'elementagames_account')]
#[ORM\Entity(repositoryClass: ElementagamesAccountRepository::class)]
class ElementagamesAccount implements GameAccountInterface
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
     * Elementa passport id: the identity of the account (deduplication, safe re-login).
     */
    #[ORM\Column(length: 64)]
    private ?string $accountUid = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sdkUid = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    #[Ignore]
    #[ORM\Column(type: EncryptedTextType::NAME)]
    private ?string $channelToken = null;

    #[Ignore]
    #[ORM\Column(type: EncryptedTextType::NAME)]
    private ?string $heiToken = null;

    /**
     * Device id sent with every SDK call. Generated once per account and reused by re-logins, so the account shows a
     * single trusted device and a re-login normally needs no captcha.
     */
    #[Ignore]
    #[ORM\Column(length: 64)]
    private ?string $udid = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tokenExpiresAt = null;

    /**
     * Set when Elementa refused the session (keep-alive or another call): the user must log in again.
     */
    #[ORM\Column(options: ['default' => '0'])]
    private ?bool $tokenRefreshFailed = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastTokenRefreshedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ['default' => new CurrentTimestamp()])]
    private ?\DateTimeInterface $addedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastSyncedAt = null;

    /**
     * @var Collection<int, ElementagamesGameProfile>
     */
    #[ORM\OneToMany(targetEntity: ElementagamesGameProfile::class, mappedBy: 'account', cascade: ['persist', 'remove'])]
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

    public function setAccountUid(string $accountUid): static
    {
        $this->accountUid = $accountUid;

        return $this;
    }

    public function getSdkUid(): ?string
    {
        return $this->sdkUid;
    }

    public function setSdkUid(?string $sdkUid): static
    {
        $this->sdkUid = $sdkUid;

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

    #[Ignore]
    public function getChannelToken(): ?string
    {
        return $this->channelToken;
    }

    public function setChannelToken(#[\SensitiveParameter] string $channelToken): static
    {
        $this->channelToken = $channelToken;

        return $this;
    }

    #[Ignore]
    public function getHeiToken(): ?string
    {
        return $this->heiToken;
    }

    public function setHeiToken(#[\SensitiveParameter] string $heiToken): static
    {
        $this->heiToken = $heiToken;

        return $this;
    }

    #[Ignore]
    public function getUdid(): ?string
    {
        return $this->udid;
    }

    public function setUdid(string $udid): static
    {
        $this->udid = $udid;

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

    public function isTokenRefreshFailed(): ?bool
    {
        return $this->tokenRefreshFailed;
    }

    public function setTokenRefreshFailed(bool $tokenRefreshFailed): static
    {
        $this->tokenRefreshFailed = $tokenRefreshFailed;

        return $this;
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

    public function getAddedAt(): ?\DateTimeInterface
    {
        return $this->addedAt;
    }

    public function getLastSyncedAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncedAt;
    }

    public function setLastSyncedAt(?\DateTimeImmutable $lastSyncedAt): static
    {
        $this->lastSyncedAt = $lastSyncedAt;

        return $this;
    }

    /**
     * @return Collection<int, ElementagamesGameProfile>
     */
    public function getGameProfiles(): Collection
    {
        return $this->gameProfiles;
    }

    public function addGameProfile(ElementagamesGameProfile $gameProfile): static
    {
        if (!$this->gameProfiles->contains($gameProfile)) {
            $this->gameProfiles->add($gameProfile);
            $gameProfile->setAccount($this);
        }

        return $this;
    }

    public function removeGameProfile(ElementagamesGameProfile $gameProfile): static
    {
        $this->gameProfiles->removeElement($gameProfile);

        return $this;
    }
}
