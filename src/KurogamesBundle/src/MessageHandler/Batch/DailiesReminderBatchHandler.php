<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\KurogamesBundle\Message\Batch\DailiesReminderBatchMessage;
use App\KurogamesBundle\Message\Profile\DailiesReminderProfileMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @extends AbstractBatchTaskMessageHandler<DailiesReminderBatchMessage>
 */
#[AsMessageHandler]
class DailiesReminderBatchHandler extends AbstractBatchTaskMessageHandler
{
    public function __invoke(DailiesReminderBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, string $gameBiz): iterable
    {
        yield new DailiesReminderProfileMessage($gameProfileId);
    }
}
