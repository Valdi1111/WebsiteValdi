<?php

namespace App\CoreBundle\Model\Admin;

use App\CoreBundle\Service\Discord\DiscordWebhookTokenLogProcessor;
use App\CoreBundle\Service\Logging\UrlCredentialLogProcessor;
use App\CoreBundle\Service\Telegram\TelegramBotTokenLogProcessor;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * A message that failed for good, as the background jobs admin page sees it (GET /api/admin/failed-messages).
 *
 * Never the content of the message: it can hold credentials (the authkey of a pulls import) or a password link (a
 * queued email).
 */
final readonly class FailedMessageView
{
    /**
     * @param string                  $id                unique only within its failure transport
     * @param string|null             $originalTransport the queue it failed in; null when the message cannot be read
     * @param string                  $messageClass      may no longer exist
     * @param \DateTimeInterface|null $failedAt          null when the message cannot be read
     * @param string|null             $exceptionClass    null when the message cannot be read
     * @param string|null             $exceptionMessage  without the secrets of the URLs
     * @param string|null             $exceptionDetails  the whole error to analyze it: the message and the stack trace of
     *                                                   each exception, without the secrets of the URLs
     * @param int                     $retryCount        automatic retries made before giving up
     */
    public function __construct(
        public string $id,
        public string $failureTransport,
        public ?string $originalTransport,
        public string $messageClass,
        public ?\DateTimeInterface $failedAt,
        public ?string $exceptionClass,
        public ?string $exceptionMessage,
        public ?string $exceptionDetails,
        public int $retryCount,
    ) {
    }

    public static function fromEnvelope(Envelope $envelope, string $failureTransport): self
    {
        $message = $envelope->getMessage();
        $error = $envelope->last(ErrorDetailsStamp::class);
        // One for each automatic retry, then the one of the failure, whose count is always 0
        $redeliveries = $envelope->all(RedeliveryStamp::class);
        $failure = array_pop($redeliveries);

        return new self(
            (string) FailedMessageRepository::getMessageId($envelope),
            $failureTransport,
            $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName(),
            $message instanceof \__PHP_Incomplete_Class ? ((array) $message)['__PHP_Incomplete_Class_Name'] : $message::class,
            $failure?->getRedeliveredAt(),
            $error?->getExceptionClass(),
            $error === null ? null : self::redact($error->getExceptionMessage()),
            // Messenger stores no trace for a RecoverableExceptionInterface
            $error === null ? null : self::redact($error->getFlattenException()?->getAsString() ?? $error->getExceptionClass().': '.$error->getExceptionMessage()),
            array_last($redeliveries)?->getRetryCount() ?? 0,
        );
    }

    /**
     * The errors of the HttpClient quote the whole URL of the request: the credentials are in its query string (authkey
     * of Hoyoverse, token of Gryphline) or in its path (Telegram bot, Discord webhooks).
     */
    private static function redact(string $exceptionMessage): string
    {
        return DiscordWebhookTokenLogProcessor::redact(TelegramBotTokenLogProcessor::redact(UrlCredentialLogProcessor::redact($exceptionMessage)));
    }
}
