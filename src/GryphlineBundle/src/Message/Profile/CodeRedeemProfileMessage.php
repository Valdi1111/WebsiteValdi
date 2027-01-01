<?php

namespace App\GryphlineBundle\Message\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Code\RedeemCode;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Redeems codes for a profile.
 */
#[AsMessage('gryphline_redeem')]
class CodeRedeemProfileMessage implements ProfileTaskMessageInterface
{
    /**
     * @param list<RedeemCode> $codes
     */
    public function __construct(
        private readonly int $gameProfileId,
        private readonly array $codes,
    ) {
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }

    /**
     * @return list<RedeemCode>
     */
    public function getCodes(): array
    {
        return $this->codes;
    }
}
