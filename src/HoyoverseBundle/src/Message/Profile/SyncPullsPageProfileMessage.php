<?php

namespace App\HoyoverseBundle\Message\Profile;

use App\GamesBundle\Message\PacedMessageInterface;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Represents a pagination task to fetch, parse, and persist a single page
 * of gacha/pull records for a specific game profile and banner type.
 *
 * Each page queues the next one. PagePaceMiddleware sets the pace, the same
 * for the pages of all the users.
 */
#[AsMessage('hoyoverse_pulls')]
class SyncPullsPageProfileMessage implements ProfileTaskMessageInterface, PacedMessageInterface
{
    /**
     * @param array<string, mixed> $extraQueryParams
     */
    public function __construct(
        private readonly int     $gameProfileId,
        private readonly string  $gachaType,
        private readonly string  $endId = '0',
        private readonly ?string $authkey = null,
        private readonly array   $extraQueryParams = [],
        private readonly ?string $operationId = null
    ) {
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }

    public function getGachaType(): string
    {
        return $this->gachaType;
    }

    public function getEndId(): string
    {
        return $this->endId;
    }

    public function getAuthkey(): ?string
    {
        return $this->authkey;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtraQueryParams(): array
    {
        return $this->extraQueryParams;
    }

    public function getOperationId(): ?string
    {
        return $this->operationId;
    }

    public static function getPaceKey(): string
    {
        return 'hoyoverse_pulls';
    }
}
