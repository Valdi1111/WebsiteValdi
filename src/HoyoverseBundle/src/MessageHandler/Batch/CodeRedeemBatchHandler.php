<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\CodeRedeemBatchMessage;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
use App\HoyoverseBundle\Model\Game\HasCodeRedemptionInterface;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ServiceCollectionInterface;

#[AsMessageHandler]
class CodeRedeemBatchHandler
{
    private int $totalDispatched = 0;

    /**
     * @param HoyoverseGameProfileRepository $gameProfileRepository
     * @param ServiceCollectionInterface<GameInterface&HasCodeRedemptionInterface> $locator
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly HoyoverseGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'hoyoverse.game.redeemable')]
        private readonly ServiceCollectionInterface     $locator,
        #[Target('hoyoverse')]
        private readonly LoggerInterface                $logger,
        private readonly ManualCodeNotifier             $manualCodeNotifier,
        #[Target('hoyoverse.redemption_history.cache')]
        private readonly CacheItemPoolInterface         $cache,
        private readonly MessageBusInterface            $bus,
        private readonly HoyolabCookieUtilsService      $cookieUtils,
    )
    {
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    public function getCache(): CacheItemPoolInterface
    {
        return $this->cache;
    }

    public function __invoke(CodeRedeemBatchMessage $message): void
    {
        $this->totalDispatched = 0;

        $this->getLogger()->info(sprintf(
            'Batch [%s]: dispatching tasks for %d eligible game service(s).',
            static::class,
            $this->locator->count()
        ));

        foreach ($this->locator->getProvidedServices() as $serviceId => $serviceClass) {
            $gameService = $this->locator->get($serviceId);
            $this->handleGameTask($gameService, $message);
        }

        $this->getLogger()->info(sprintf(
            'Batch [%s] completed. Dispatched %d code redeem message(s).',
            static::class,
            $this->totalDispatched
        ));
    }

    protected function handleGameTask(GameInterface&HasCodeRedemptionInterface $gameService, CodeRedeemBatchMessage $message): void
    {
        try {
            $featureField = $message->getFeatureFlagField();
            $gameProfiles = $this->gameProfileRepository->findEligibleProfiles($featureField, gameBiz: $gameService::getGameBiz());
            if ($gameProfiles === []) {
                return;
            }

            $redeemableCodes = $gameService->fetchRedeemableCodes();
            if (empty($redeemableCodes)) {
                return;
            }

            // Manual redeem: one notification for all the players
            if (!$gameService instanceof HasAutoCodeRedemptionInterface) {
                $this->handleManualCodes($gameService, $redeemableCodes, $gameProfiles);
                return;
            }

            // Auto redeem: fetch active game profiles for this game service
            /** @var GameInterface&HasAutoCodeRedemptionInterface $gameService */
            $this->handleAutoCodes($gameService, $redeemableCodes, $gameProfiles);
        } catch (\Throwable $e) {
            $this->getLogger()->error(sprintf(
                'Error processing game  %s in task "%s": %s',
                $gameService->getGameName(),
                static::class,
                $e->getMessage()
            ), [
                'exception' => $e,
                'game' => $gameService->getGameName(),
            ]);
        }
    }

    /**
     * @param GameInterface&HasCodeRedemptionInterface $gameService
     * @param RedeemableCode[] $redeemableCodes
     * @param HoyoverseGameProfile[] $gameProfiles
     * @return void
     */
    private function handleManualCodes(GameInterface&HasCodeRedemptionInterface $gameService, array $redeemableCodes, array $gameProfiles): void
    {
        // The memory of older versions, one key per game: a code that has it was already notified
        $newCodes = array_filter(
            $redeemableCodes,
            fn (RedeemableCode $code): bool => !$this->getCache()->hasItem(sprintf('manual_redeemed_%d_%s', $gameService::getGameId(), $code->getCode()))
        );

        $this->manualCodeNotifier->notifyProfiles($this->getCache(), $gameProfiles, self::toManualCodes($newCodes), $gameService->getCodeRedemptionManualReason());
    }

    /**
     * @param GameInterface&HasAutoCodeRedemptionInterface $gameService
     * @param RedeemableCode[] $redeemableCodes
     * @param HoyoverseGameProfile[] $gameProfiles
     * @return void
     */
    private function handleAutoCodes(GameInterface&HasAutoCodeRedemptionInterface $gameService, array $redeemableCodes, array $gameProfiles): void
    {
        foreach ($gameProfiles as $gameProfile) {
            $profileId = $gameProfile->getId();

            // Without the redemption tokens the API call can only fail: ask the user to redeem the codes by hand instead
            if (!$this->cookieUtils->canRedeemCodes($gameProfile->getAccount()?->getCookie())) {
                $this->notifyManualRedemption($gameService, $gameProfile, $redeemableCodes);
                continue;
            }

            foreach ($redeemableCodes as $redeemableCode) {
                $redeemedKey = sprintf('redeemed_%d_%s', $profileId, $redeemableCode->getCode());
                $pendingKey = sprintf('pending_%d_%s', $profileId, $redeemableCode->getCode());

                // 1. Already permanently redeemed?
                if ($this->getCache()->hasItem($redeemedKey)) {
                    continue;
                }

                // 2. Already queued? (Temporary lock)
                if ($this->getCache()->hasItem($pendingKey)) {
                    continue;
                }

                // 3. Set the "queued" lock (30-minute safety TTL in case of worker crashes)
                $pendingItem = $this->getCache()->getItem($pendingKey);
                $pendingItem->set(true);
                $pendingItem->expiresAfter(1800);
                $this->getCache()->save($pendingItem);

                // Dispatch immediately: rate limiting is handled directly by the worker
                $this->bus->dispatch(
                    new CodeRedeemProfileMessage($profileId, $redeemableCode)
                );

                $this->totalDispatched++;
            }
        }
    }

    /**
     * Auto-redeemable game, but the account cookie lacks cookie_token_v2/account_mid_v2/account_id_v2: notifies the new
     * codes once per profile, with the redemption link, instead of attempting a call that would fail.
     *
     * @param RedeemableCode[] $redeemableCodes
     */
    private function notifyManualRedemption(GameInterface&HasAutoCodeRedemptionInterface $gameService, HoyoverseGameProfile $gameProfile, array $redeemableCodes): void
    {
        // Skip the codes already redeemed before the tokens went missing
        $codes = array_filter(
            $redeemableCodes,
            fn (RedeemableCode $code): bool => !$this->getCache()->hasItem(sprintf('redeemed_%d_%s', $gameProfile->getId(), $code->getCode()))
        );

        $this->manualCodeNotifier->notifyProfile(
            $this->getCache(),
            $gameProfile,
            self::toManualCodes($codes),
            'Automatic redemption is not configured for this account.',
            $gameService->getRedemptionLink(),
        );
    }

    /**
     * @param RedeemableCode[] $redeemableCodes
     *
     * @return list<RedeemCode>
     */
    private static function toManualCodes(array $redeemableCodes): array
    {
        return array_values(array_map(
            static fn (RedeemableCode $code): RedeemCode => new RedeemCode((string) $code->getCode(), array_values($code->getRewards())),
            $redeemableCodes
        ));
    }
}
