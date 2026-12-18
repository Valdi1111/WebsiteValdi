<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\GamesBundle\Exception\PullProfileLockedException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesRecordExpiredException;
use App\KurogamesBundle\Message\Profile\ImportConveneRecordsMessage;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Pull\ConveneUrlImportService;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use App\KurogamesBundle\Service\Pull\WwConveneBanners;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Imports one banner type of a pasted convene history URL, then queues the next type with a jittered delay: the
 * thirteen types of an import form a chain, so an expired link stops it at once and the convene record API never
 * sees two requests of the same import together.
 *
 * The URL (and its record id, a credential) is not in the message: it waits next to the operation in the cache
 * of the tracker, and is removed when the operation ends. The handler never throws either, whatever fails (the
 * cache, the database, the queue): nothing of an import may be retried by the transport nor parked in the failure
 * transport. An unexpected error closes the operation, logging the class of the exception only.
 *
 * A failed banner is reported on the operation and the chain goes on; under lock contention the same message is
 * queued again. A type delivered twice (already completed) only passes the chain on, so a duplicate can never
 * end it.
 *
 * The API answers "code -1" both for an expired record id and for a passing failure. On the first type it is
 * read as an expired link. Once a type of the same operation has succeeded the link was valid moments ago: the
 * type is asked once more after a short delay, and only a second "-1" ends the import as expired.
 */
#[AsMessageHandler]
class ImportConveneRecordsHandler
{
    public const string EXPIRED_MESSAGE = 'The Convene link has expired (it lasts about an hour): open the Convene History in game again and copy the new link.';
    public const string UNEXPECTED_MESSAGE = 'Unexpected error during the import.';

    /** Jitter between two banner types (milliseconds) */
    private const int DELAY_MIN_MS = 1500;
    private const int DELAY_MAX_MS = 2500;

    private const int LOCK_RETRY_DELAY_MS = 2000;
    private const int MAX_LOCK_RETRIES = 30;

    /** A "code -1" after a successful type is asked again once, after this delay */
    public const int EXPIRED_RETRY_DELAY_MS = 8000;
    private const int MAX_EXPIRED_RETRIES = 1;

    public function __construct(
        private readonly KurogamesGameProfileRepository $gameProfileRepository,
        private readonly ConveneUrlImportService $importService,
        private readonly PullOperationTracker $operationTracker,
        private readonly MessageBusInterface $bus,
        #[Target('kurogames.ww')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ImportConveneRecordsMessage $message): void
    {
        try {
            $this->handle($message);
        } catch (\Throwable $e) {
            // Never rethrown: see the class comment. The message of the exception may quote anything: not logged
            try {
                $this->logger->error('Convene import stopped by an unexpected error.', [
                    'exception_class' => $e::class,
                    'card_pool_type' => $message->getCardPoolType(),
                ]);
                $this->closeOperation($message->getOperationId(), self::UNEXPECTED_MESSAGE);
            } catch (\Throwable) {
                // Best effort: the operation is then closed by the stale check of the next import
            }
        }
    }

    private function handle(ImportConveneRecordsMessage $message): void
    {
        $operationId = $message->getOperationId();
        $cardPoolType = $message->getCardPoolType();
        $bannerKey = (string) $cardPoolType;
        $bannerName = WwConveneBanners::getName($cardPoolType);

        // An operation that is gone or closed (expired link, queueing failure) must not reach Kuro nor be reopened
        $operation = $this->operationTracker->getOperation($operationId);
        if (null === $operation || !\in_array($operation['status'] ?? null, ['queued', 'running'], true)
            || !WwConveneBanners::isType($cardPoolType)
        ) {
            return;
        }

        // Delivered twice: nothing to import, but the next type may still be waiting for this message
        if ('completed' === ($operation['banners'][$bannerKey]['status'] ?? null)) {
            $this->dispatchNext($message);

            return;
        }

        $profile = $this->gameProfileRepository->find($message->getGameProfileId());
        if (null === $profile) {
            $this->closeOperation($operationId, \sprintf('Game profile #%d not found.', $message->getGameProfileId()));

            return;
        }

        $rawUrl = $this->operationTracker->getConveneUrl($operationId);
        if (null === $rawUrl) {
            // Kept as long as the operation: gone means the hour of the link has passed
            $this->closeOperation($operationId, self::EXPIRED_MESSAGE);

            return;
        }

        try {
            $url = ConveneUrl::fromString($rawUrl);
        } catch (\InvalidArgumentException $e) {
            // Message of the bundle: it never quotes the URL
            $this->closeOperation($operationId, $e->getMessage());

            return;
        }

        try {
            $result = $this->importService->importType($profile, $url, $cardPoolType);

            $this->operationTracker->recordSyncBannerPage($operationId, $bannerKey, $result->imported, 0, true, $bannerName);
            $this->logger->info(\sprintf('Convene import of profile #%d, %s: %d new, %d already stored.', $profile->getId(), $bannerName, $result->imported, $result->skipped));
            foreach ($result->warnings as $warning) {
                $this->logger->warning(\sprintf('Convene import of profile #%d: %s', $profile->getId(), $warning));
            }
        } catch (PullProfileLockedException) {
            if ($message->getLockAttempt() < self::MAX_LOCK_RETRIES) {
                $this->dispatch($operationId, new ImportConveneRecordsMessage($operationId, $message->getGameProfileId(), $cardPoolType, $message->getLockAttempt() + 1, $message->getExpiredAttempt()), self::LOCK_RETRY_DELAY_MS);

                return;
            }

            $this->operationTracker->failSyncBanner($operationId, $bannerKey, 'Another pull operation is running for this profile.', $bannerName);
        } catch (KurogamesRecordExpiredException) {
            if ($message->getExpiredAttempt() < self::MAX_EXPIRED_RETRIES && self::hasCompletedBanner($operation)) {
                // The link worked for an earlier type: more likely a passing failure than an expiry
                $this->logger->notice(\sprintf('Convene import of profile #%d: code -1 for %s after a successful type, asked once more.', $profile->getId(), $bannerName));
                $this->dispatch($operationId, new ImportConveneRecordsMessage($operationId, $message->getGameProfileId(), $cardPoolType, 0, $message->getExpiredAttempt() + 1), self::EXPIRED_RETRY_DELAY_MS);

                return;
            }

            // Every type would answer the same: the operation ends here, with the remaining banners
            $this->closeOperation($operationId, self::EXPIRED_MESSAGE);
            $this->logger->notice(\sprintf('Convene import of profile #%d stopped at %s: the record id has expired.', $profile->getId(), $bannerName));

            return;
        } catch (KurogamesException|\UnexpectedValueException $e) {
            // Messages of the bundle: they never quote the URL
            $this->operationTracker->failSyncBanner($operationId, $bannerKey, $e->getMessage(), $bannerName);
            $this->logger->warning(\sprintf('Convene import of profile #%d failed for %s: %s', $profile->getId(), $bannerName, $e->getMessage()));
        } catch (\Throwable $e) {
            $this->operationTracker->failSyncBanner($operationId, $bannerKey, self::UNEXPECTED_MESSAGE, $bannerName);
            $this->logger->error(\sprintf('Convene import of profile #%d failed for %s.', $profile->getId(), $bannerName), [
                'exception_class' => $e::class,
            ]);
        }

        $this->dispatchNext($message);
    }

    /**
     * Queues the type after the one of $message; after the last type the URL is no longer needed.
     */
    private function dispatchNext(ImportConveneRecordsMessage $message): void
    {
        $nextType = $message->getCardPoolType() + 1;
        if (WwConveneBanners::isType($nextType)) {
            $this->dispatch($message->getOperationId(), new ImportConveneRecordsMessage($message->getOperationId(), $message->getGameProfileId(), $nextType), random_int(self::DELAY_MIN_MS, self::DELAY_MAX_MS));

            return;
        }

        $this->operationTracker->forgetConveneUrl($message->getOperationId());
    }

    /**
     * Queues a message of the chain; when the queue refuses it the operation is closed, since nothing would.
     */
    private function dispatch(string $operationId, ImportConveneRecordsMessage $message, int $delayMs): void
    {
        try {
            $this->bus->dispatch($message, [new DelayStamp($delayMs)]);
        } catch (\Throwable $e) {
            $this->closeOperation($operationId, 'The import could not be queued.');
            $this->logger->error('Convene import could not be queued.', ['exception_class' => $e::class]);
        }
    }

    /**
     * Fails the operation and drops its URL.
     */
    private function closeOperation(string $operationId, string $error): void
    {
        try {
            $this->operationTracker->failOperation($operationId, $error);
        } finally {
            $this->operationTracker->forgetConveneUrl($operationId);
        }
    }

    /**
     * @param array<string, mixed> $operation
     */
    private static function hasCompletedBanner(array $operation): bool
    {
        foreach (\is_array($operation['banners'] ?? null) ? $operation['banners'] : [] as $banner) {
            if ('completed' === ($banner['status'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
