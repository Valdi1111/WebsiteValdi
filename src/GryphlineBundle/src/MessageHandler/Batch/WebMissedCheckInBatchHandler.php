<?php

namespace App\GryphlineBundle\MessageHandler\Batch;

use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use App\GamesBundle\MessageHandler\CheckInBatchTrait;
use App\GryphlineBundle\Message\Batch\WebMissedCheckInBatchMessage;
use App\GryphlineBundle\Message\Profile\WebMissedCheckInProfileMessage;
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

    protected function createProfileMessages(int $gameProfileId, string $gameBiz): iterable
    {
        yield new WebMissedCheckInProfileMessage($gameProfileId)->withSlot($this->openSlot(CheckInSummaries::MISSED_CHECK_IN, $gameProfileId));
    }
}
