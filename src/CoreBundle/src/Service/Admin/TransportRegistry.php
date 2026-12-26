<?php

namespace App\CoreBundle\Service\Admin;

use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The Messenger transports by name.
 */
class TransportRegistry
{
    /** Prefix that AddScheduleMessengerPass gives to the transport of a schedule */
    private const string SCHEDULER_PREFIX = 'scheduler_';

    /**
     * @param ServiceProviderInterface<ReceiverInterface> $transports
     */
    public function __construct(
        #[AutowireLocator('messenger.receiver', indexAttribute: 'alias')]
        private readonly ServiceProviderInterface $transports,
        private readonly FailedMessageRepository $failedMessages,
    ) {
    }

    /**
     * The transports that messenger:consume reads for an argument (a name or a regular expression), found as
     * ConsumeMessagesCommand::execute() does.
     *
     * @return list<string>
     */
    public function match(string $receiver): array
    {
        // Silenced: an argument read from a command line can be an invalid regular expression
        return array_values(@preg_grep(sprintf('{^%s$}', $receiver), $this->getNames()) ?: []);
    }

    /**
     * @return list<string> without the failure transports and the ones of the schedules, which store no message to handle
     */
    public function getQueueNames(): array
    {
        return array_values(array_filter(
            array_diff($this->getNames(), $this->failedMessages->getTransportNames()),
            static fn (string $name): bool => !str_starts_with($name, self::SCHEDULER_PREFIX),
        ));
    }

    public function findMessage(string $transport, mixed $id): ?Envelope
    {
        $receiver = $this->transports->get($transport);

        return $receiver instanceof ListableReceiverInterface ? $receiver->find($id) : null;
    }

    /**
     * @return list<string>
     */
    private function getNames(): array
    {
        return array_keys($this->transports->getProvidedServices());
    }
}
