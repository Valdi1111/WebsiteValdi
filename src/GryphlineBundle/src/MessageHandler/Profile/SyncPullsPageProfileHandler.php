<?php

namespace App\GryphlineBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Game\HasManualPullsInterface;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Entity\GryphlinePull;
use App\GryphlineBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasAutoPullImportInterface;
use App\GryphlineBundle\Model\RuntimeAccountData;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Repository\GryphlinePullRepository;
use App\GryphlineBundle\Service\Pull\ManualPullService;
use App\GryphlineBundle\Service\Pull\PullBackupImportService;
use App\GryphlineBundle\Service\Pull\PullOperationTracker;
use App\GryphlineBundle\Service\Pull\PullSyntheticReconcilerManager;
use App\GryphlineBundle\Service\SkportAuthService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * @implements AbstractProfileTaskMessageHandler<SyncPullsPageProfileMessage>
 */
#[AsMessageHandler]
class SyncPullsPageProfileHandler extends AbstractProfileTaskMessageHandler
{
    /** How long the streams of a profile share a u8_token */
    private const int U8_TOKEN_SECONDS = 600;

    private const float LOCK_TTL_SECONDS = 60.0;

    /** Tokens by profile id, in the memory of the worker only: each one gives access to the pulls of a player */
    private ?ArrayAdapter $u8Tokens = null;

    public function __construct(
        GryphlineGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'gryphline.game.biz', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameBiz,
        #[Target('gryphline')]
        LoggerInterface $logger,
        GamesNotifier $notificationService,
        private readonly SkportAuthService $authService,
        private readonly GryphlinePullRepository $pullRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $bus,
        private readonly PullSyntheticReconcilerManager $syntheticReconcilerManager,
        private readonly PullOperationTracker $operationTracker,
        private readonly LockFactory $lockFactory,
        private readonly ManualPullService $manualPullService,
    ) {
        parent::__construct(
            $gameProfileRepository,
            $locatorByGameBiz,
            $logger,
            $notificationService
        );
    }

    public function __invoke(SyncPullsPageProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void {
        if (!$gameService instanceof HasAutoPullImportInterface) {
            return;
        }

        if (!$message instanceof SyncPullsPageProfileMessage) {
            return;
        }

        $profile = $accountData->getGameProfile();
        $profileId = (int) $profile->getId();
        $category = $message->getCategory();
        $operationId = $message->getOperationId();
        $bannerName = $gameService->getSyncStreams()[$category]
            ?? $gameService->getGachaConfig()->getBannerTypes()[$category]
            ?? ('Banner ' . $category);

        // Acquire per-profile lock to prevent overlapping backup imports or concurrent pull syncs
        $lock = $this->lockFactory->createLock(PullBackupImportService::getProfileLockKey($profileId), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire(false)) {
            $this->bus->dispatch($message, [new DelayStamp(2000)]);

            return;
        }

        try {
            $account = $profile->getAccount();
            $u8Token = $message->getU8Token();

            // 1. Resolve or generate u8_token on the first page if not already carried in the message
            if ($u8Token === null || $u8Token === '') {
                // A flagged account first renews its session, which verifies the identity of its token
                if ($account?->isTokenRefreshFailed()) {
                    $this->getU8Tokens()->delete((string) $profileId);
                }
                $u8Token = $this->getU8Tokens()->get(
                    (string) $profileId,
                    fn (): string => $this->authService->getEndfieldU8Token($account, $profile->getGameUid())
                );
            }

            // 2. Streams read banner by banner list their banners on the first page
            $poolId = $message->getPoolId();
            $pendingPoolIds = $message->getPendingPoolIds();
            if ($poolId === null && $gameService->requiresPoolId($category)) {
                $pendingPoolIds = $gameService->fetchStreamPoolIds($profile, $category, $u8Token);
                $poolId = array_shift($pendingPoolIds);

                if ($poolId === null) {
                    $this->finishStream($profile, $gameService, $category, $operationId, 0, 0, $bannerName);

                    return;
                }
            }

            // 3. Fetch the records of the current page from the upstream API
            $nextSeqId = null;
            $pulls = $gameService->fetchPullsPage(
                $profile,
                $category,
                $u8Token,
                $message->getSeqId(),
                $nextSeqId,
                $poolId
            );

            if (empty($pulls) && ($nextSeqId === null || $nextSeqId === '')) {
                // Last page of the banner: earlier pages (separate messages) may have stored new pulls
                if ($pendingPoolIds !== []) {
                    $this->dispatchNextPool($message, $u8Token, $pendingPoolIds);
                    $this->recordPage($operationId, $category, 0, 0, false, $bannerName);
                } else {
                    $this->finishStream($profile, $gameService, $category, $operationId, 0, 0, $bannerName);
                }

                return;
            }

            // 4. Persist new records, reconcile synthetic backup pulls, and stop on first existing official record
            $pageHasExistingPull = false;
            $newCount = 0;
            $promotedCount = 0;

            foreach ($pulls as $pull) {
                if ($this->pullRepository->existsByProfileAndSeqId($profile, (string) $pull->getSeqId(), $pull->getPoolCategory())) {
                    $this->warnOnPoolTypeMismatch($profile, $pull);
                    $pageHasExistingPull = true;
                    break;
                }

                // Delegate synthetic pull promotion to registered backup reconcilers (if any)
                $promoted = $this->syntheticReconcilerManager->reconcile($profile, $pull, $gameService);
                if ($promoted !== null) {
                    $promotedCount++;
                    continue;
                }

                $this->entityManager->persist($pull);
                $newCount++;
            }

            // 5. Continue pagination if no existing record was hit and the upstream API indicates more records exist,
            // then go on with the next banner of the stream, if any.
            // The next message is queued before this page is committed: a retry of a committed page stops on its own
            // (already stored) pulls, so a failure after the flush must not be able to drop the continuation.
            // If the flush fails instead, the retry queues the next page again and that duplicate stops on its first pull.
            $hasMorePages = !$pageHasExistingPull && $nextSeqId !== null && $nextSeqId !== '';

            if ($hasMorePages) {
                $this->bus->dispatch(new SyncPullsPageProfileMessage(
                    $profile->getId(),
                    $category,
                    $nextSeqId,
                    $u8Token,
                    $operationId,
                    $poolId,
                    $pendingPoolIds
                ));
            } elseif ($pendingPoolIds !== []) {
                $this->dispatchNextPool($message, $u8Token, $pendingPoolIds);
            }

            // 6. Commit the page, then realign the banners of the stream on its last page
            if ($newCount > 0 || $promotedCount > 0) {
                $this->entityManager->flush();

                $this->logger->info(sprintf(
                    'Recorded %d new and promoted %d synthetic pull(s) for %s (Category %s%s, seq_id %s).',
                    $newCount,
                    $promotedCount,
                    $profile->getNickname(),
                    $category,
                    $poolId !== null ? ', pool ' . $poolId : '',
                    $message->getSeqId() ?? 'initial'
                ));
            }

            if (!$hasMorePages && $pendingPoolIds === []) {
                $this->finishStream($profile, $gameService, $category, $operationId, $newCount, $promotedCount, $bannerName);
            } else {
                $this->recordPage($operationId, $category, $newCount, $promotedCount, false, $bannerName);
            }
        } catch (\Throwable $e) {
            // The token may be the reason: the next attempt asks for another one
            $this->getU8Tokens()->delete((string) $profileId);
            if ($operationId !== null) {
                $this->operationTracker->failSyncBanner($operationId, $category, PullOperationTracker::describeFailure($e), $bannerName);
            }

            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function getU8Tokens(): ArrayAdapter
    {
        return $this->u8Tokens ??= new ArrayAdapter(self::U8_TOKEN_SECONDS);
    }

    /**
     * Queues the first page of the next banner of a stream read banner by banner.
     *
     * @param list<string> $pendingPoolIds Banners still to read, the next one first
     */
    private function dispatchNextPool(SyncPullsPageProfileMessage $message, string $u8Token, array $pendingPoolIds): void
    {
        $nextPoolId = array_shift($pendingPoolIds);

        $this->bus->dispatch(new SyncPullsPageProfileMessage(
            $message->getGameProfileId(),
            $message->getCategory(),
            null,
            $u8Token,
            $message->getOperationId(),
            $nextPoolId,
            $pendingPoolIds
        ));
    }

    /**
     * Last page of a stream: realigns its banners and closes it in the operation tracker.
     */
    private function finishStream(
        GryphlineGameProfile $profile,
        HasAutoPullImportInterface $gameService,
        string $category,
        ?string $operationId,
        int $newCount,
        int $promotedCount,
        string $bannerName
    ): void {
        $this->realignStream($profile, $gameService, $category);
        $this->recordPage($operationId, $category, $newCount, $promotedCount, true, $bannerName);
    }

    private function recordPage(?string $operationId, string $category, int $newCount, int $promotedCount, bool $isLast, string $bannerName): void
    {
        if ($operationId !== null) {
            $this->operationTracker->recordSyncBannerPage($operationId, $category, $newCount, $promotedCount, $isLast, $bannerName);
        }
    }

    /**
     * A stored record with the same seq id but another pool type means the record API numbers that pool type on its
     * own (the sync would then stop early and silently import nothing), or that its banner group changed.
     */
    private function warnOnPoolTypeMismatch(GryphlineGameProfile $profile, GryphlinePull $pull): void
    {
        $storedPoolType = $this->pullRepository->findPoolTypeBySeqId($profile, (string) $pull->getSeqId(), (string) $pull->getPoolCategory());
        if ($storedPoolType !== null && $storedPoolType !== $pull->getPoolType()) {
            $this->logger->warning(sprintf(
                'Endfield record %s of %s is stored as %s but now comes as %s: the sync stopped on it.',
                (string) $pull->getSeqId(),
                $profile->getNickname(),
                $storedPoolType,
                (string) $pull->getPoolType()
            ));
        }
    }

    /**
     * Realigns the manual pulls and fillers of the banners a stream feeds (the profile lock is held by the caller).
     */
    private function realignStream(GryphlineGameProfile $profile, HasAutoPullImportInterface $gameService, string $category): void
    {
        if (!$gameService instanceof HasManualPullsInterface) {
            return;
        }

        $bannerGroups = $gameService->getGachaConfig()->getBannerGroups('categories');
        foreach ($gameService->getSyncStreamBanners($category) as $bannerKey) {
            if (isset($bannerGroups[$bannerKey])) {
                $this->manualPullService->realign($profile, $gameService, $bannerKey);
            }
        }
    }
}
