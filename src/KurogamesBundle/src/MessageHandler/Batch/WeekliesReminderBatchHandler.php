<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\KurogamesBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\KurogamesBundle\Message\Profile\WeekliesReminderProfileMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @extends AbstractBatchTaskMessageHandler<WeekliesReminderBatchMessage>
 */
#[AsMessageHandler]
class WeekliesReminderBatchHandler extends AbstractBatchTaskMessageHandler
{
    public function __invoke(WeekliesReminderBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, string $gameBiz): iterable
    {
        yield new WeekliesReminderProfileMessage($gameProfileId);
    }
}
