<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\KurogamesBundle\Message\Batch\StaminaCheckBatchMessage;
use App\KurogamesBundle\Message\Profile\StaminaCheckProfileMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @extends AbstractBatchTaskMessageHandler<StaminaCheckBatchMessage>
 */
#[AsMessageHandler]
class StaminaCheckBatchHandler extends AbstractBatchTaskMessageHandler
{
    public function __invoke(StaminaCheckBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, string $gameBiz): iterable
    {
        yield new StaminaCheckProfileMessage($gameProfileId);
    }
}
