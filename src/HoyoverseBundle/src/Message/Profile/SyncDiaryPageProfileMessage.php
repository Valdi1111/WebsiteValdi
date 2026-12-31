<?php

namespace App\HoyoverseBundle\Message\Profile;

use App\GamesBundle\Message\PacedMessageInterface;
use App\GamesBundle\Message\ProfileTaskMessageInterface;

use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Represents a pagination task to fetch, parse, and persist a single page
 * of diary ledger entries for a specific game profile, currency, and billing period.
 *
 * Each page queues the next one. PagePaceMiddleware sets the pace, the same for the pages of all the users.
 * The state of the month (HoyoverseDiaryMonth) says which page is the next one:
 * a message for another page does nothing.
 */
#[AsMessage('hoyoverse_diary')]
class SyncDiaryPageProfileMessage implements ProfileTaskMessageInterface, PacedMessageInterface
{
    public function __construct(
        private readonly int               $gameProfileId,
        private readonly GameDiaryCurrency $currency,
        private readonly string            $month,
        private readonly string            $period,
        private readonly int               $page
    )
    {
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }

    public function getCurrency(): GameDiaryCurrency
    {
        return $this->currency;
    }

    public function getMonth(): string
    {
        return $this->month;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public static function getPaceKey(): string
    {
        return 'hoyoverse_diary';
    }
}
