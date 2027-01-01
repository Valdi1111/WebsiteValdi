<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use App\GamesBundle\MessageHandler\CheckInBatchTrait;
use App\HoyoverseBundle\Message\Batch\WebCheckInBatchMessage;
use App\HoyoverseBundle\Message\Profile\WebCheckInProfileMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @implements AbstractBatchTaskMessageHandler<WebCheckInBatchMessage>
 */
#[AsMessageHandler]
class WebCheckInBatchHandler extends AbstractBatchTaskMessageHandler
{
    use CheckInBatchTrait;

    public function __invoke(WebCheckInBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, int $gameId): iterable
    {
        yield new WebCheckInProfileMessage($gameProfileId)->withSlot($this->openSlot(CheckInSummaries::CHECK_IN, $gameProfileId));
    }
}