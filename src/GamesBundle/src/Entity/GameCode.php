<?php

namespace App\GamesBundle\Entity;

use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Repository\GameCodeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A redeem code of a game, the same for every user. GameCodes writes it from the source of the codes.
 *
 * A row is never deleted: a code that leaves the source is not active any more, and one that comes back is active again
 * without another notification.
 */
#[ORM\Table(name: 'games_code')]
#[ORM\UniqueConstraint(name: 'UNIQ_games_code', columns: ['game', 'code'])]
#[ORM\Entity(repositoryClass: GameCodeRepository::class)]
class GameCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Slug of the game (GameDescriptor) */
    #[ORM\Column(length: 16)]
    private string $game;

    #[ORM\Column(length: 64)]
    private string $code;

    /** @var list<string> */
    #[ORM\Column]
    private array $rewards;

    /** When the site first read it */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $seenAt;

    /** Whether the source still lists it */
    #[ORM\Column]
    private bool $active = true;

    /** When the players were told. Null for a game whose codes the site redeems, and until a player can be reached */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $announcedAt = null;

    public function __construct(string $game, RedeemCode $code, \DateTimeImmutable $seenAt)
    {
        $this->game = $game;
        $this->code = $code->code;
        $this->rewards = $code->rewards;
        $this->seenAt = $seenAt;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * @return list<string>
     */
    public function getRewards(): array
    {
        return $this->rewards;
    }

    public function getSeenAt(): \DateTimeImmutable
    {
        return $this->seenAt;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @param RedeemCode|null $code as the source lists it now, null when it does not any more
     */
    public function update(?RedeemCode $code): void
    {
        $this->active = $code !== null;
        $this->code = $code->code ?? $this->code;
        $this->rewards = $code?->rewards ?: $this->rewards;
    }

    public function isAnnounced(): bool
    {
        return $this->announcedAt !== null;
    }

    public function announce(\DateTimeImmutable $at): void
    {
        $this->announcedAt = $at;
    }

    public function toRedeemCode(): RedeemCode
    {
        return new RedeemCode($this->code, $this->rewards);
    }
}
