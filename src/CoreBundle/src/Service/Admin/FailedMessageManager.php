<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\Exception\CannotRetryFailedMessageException;
use App\CoreBundle\Model\Admin\FailedMessageView;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Failed messages of the background jobs admin page (/api/admin/failed-messages): the messages of every failure
 * transport, the ones that failed after all their automatic retries.
 */
class FailedMessageManager
{
    public function __construct(
        private readonly FailedMessageRepository $failedMessages,
    ) {
    }

    /**
     * @return list<FailedMessageView> latest failure first
     */
    public function getViews(): array
    {
        $views = [];
        foreach ($this->failedMessages->getTransportNames() as $failureTransport) {
            foreach ($this->failedMessages->all($failureTransport) as $envelope) {
                $views[] = FailedMessageView::fromEnvelope($envelope, $failureTransport);
            }
        }
        usort($views, static fn (FailedMessageView $a, FailedMessageView $b): int => $b->failedAt <=> $a->failedAt);

        return $views;
    }

    /**
     * @return array<string, int> failed messages by the queue they failed in; "" for the unreadable ones that name none
     */
    public function countByQueue(): array
    {
        $counts = [];
        foreach ($this->failedMessages->getTransportNames() as $failureTransport) {
            foreach ($this->failedMessages->all($failureTransport) as $envelope) {
                $queue = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName() ?? '';
                $counts[$queue] = ($counts[$queue] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function find(string $failureTransport, string $id): ?Envelope
    {
        return in_array($failureTransport, $this->failedMessages->getTransportNames(), true)
            ? $this->failedMessages->find($id, $failureTransport)
            : null;
    }

    /**
     * Sends the message back to the queue it failed in, where a worker handles it with all its automatic retries again.
     *
     * @throws CannotRetryFailedMessageException
     */
    public function retry(Envelope $envelope, string $failureTransport): void
    {
        $originalTransport = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();
        if ($originalTransport === null || $envelope->last(MessageDecodingFailedStamp::class) !== null) {
            throw new CannotRetryFailedMessageException();
        }

        // Names the queue: the bus would handle a message without one here, in the web request. The scheduled messages
        // already have the stamp
        if ($envelope->last(TransportNamesStamp::class) === null) {
            $envelope = $envelope->with(new TransportNamesStamp($originalTransport));
        }

        try {
            $this->failedMessages->redispatch($envelope, $failureTransport);
        } catch (MessengerException $e) {
            throw new CannotRetryFailedMessageException($e);
        }
    }

    public function delete(Envelope $envelope, string $failureTransport): void
    {
        $this->failedMessages->remove($envelope, $failureTransport);
    }
}
