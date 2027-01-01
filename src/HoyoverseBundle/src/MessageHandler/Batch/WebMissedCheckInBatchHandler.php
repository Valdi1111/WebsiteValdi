<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use App\GamesBundle\MessageHandler\CheckInBatchTrait;
use App\HoyoverseBundle\Message\Batch\WebMissedCheckInBatchMessage;
use App\HoyoverseBundle\Message\Profile\WebMissedCheckInProfileMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @implements AbstractBatchTaskMessageHandler<WebMissedCheckInBatchMessage>
 */
#[AsMessageHandler]
class WebMissedCheckInBatchHandler extends AbstractBatchTaskMessageHandler
{
    use CheckInBatchTrait;

    public function __invoke(WebMissedCheckInBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, int $gameId): iterable
    {
        yield new WebMissedCheckInProfileMessage($gameProfileId)->withSlot($this->openSlot(CheckInSummaries::MISSED_CHECK_IN, $gameProfileId));
    }
}