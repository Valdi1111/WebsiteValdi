<?php

namespace App\MangaBundle\MessageHandler;

use App\MangaBundle\Message\ConvertPartsMessage;
use App\MangaBundle\Service\Convert\PartConverter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
class ConvertPartsMessageHandler
{
    public function __construct(
        private readonly PartConverter       $converter,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ConvertPartsMessage $message): void
    {
        $left = $this->converter->run($message);
        if ($left !== []) {
            $this->bus->dispatch(new ConvertPartsMessage($message->libraryId, $message->conversionId, $left));
        }
    }
}
