<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\CodeRedeemBatchMessage;
use App\HoyoverseBundle\Message\Profile\CodeRedeemProfileMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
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
     * @param ServiceCollectionInterface<GameInterface&HasCodeNotificationsInterface> $locator
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly HoyoverseGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'hoyoverse.game.redeemable')]
        private readonly ServiceCollectionInterface     $locator,
        #[Target('hoyoverse')]
        private readonly LoggerInterface                $logger,
        private readonly RedeemCodeNotifier             $codes,
        private readonly ManualCodeNotifier             $manualCodeNotifier,
        private readonly RedeemedCodes                  $redeemedCodes,
        #[Target('hoyoverse.redeem_attempts.cache')]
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

    protected function handleGameTask(GameInterface&HasCodeNotificationsInterface $gameService, CodeRedeemBatchMessage $message): void
    {
        try {
            $featureField = $message->getFeatureFlagField();
            $gameProfiles = $this->gameProfileRepository->findEligibleProfiles($featureField, gameBiz: $gameService::getGameBiz());
            if ($gameProfiles === []) {
                return;
            }

            $codes = $this->codes->readCodes($gameService, $gameProfiles[0], inCapitals: true);
            if ($codes === []) {
                return;
            }

            // Manual redeem: one notification for all the players
            if (!$gameService instanceof HasAutoCodeRedemptionInterface) {
                $this->manualCodeNotifier->announce($gameProfiles, $codes, $gameService->getRedeemCodeInstructions());
                return;
            }

            // Auto redeem: fetch active game profiles for this game service
            /** @var GameInterface&HasAutoCodeRedemptionInterface $gameService */
            $this->handleAutoCodes($gameService, array_map(static fn (GameCode $code): RedeemCode => $code->toRedeemCode(), $codes), $gameProfiles);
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
     * @param GameInterface&HasAutoCodeRedemptionInterface $gameService
     * @param list<RedeemCode> $codes
     * @param HoyoverseGameProfile[] $gameProfiles
     * @return void
     */
    private function handleAutoCodes(GameInterface&HasAutoCodeRedemptionInterface $gameService, array $codes, array $gameProfiles): void
    {
        foreach ($gameProfiles as $gameProfile) {
            $profileId = $gameProfile->getId();
            $openCodes = $this->redeemedCodes->findOpen($gameProfile, $codes);

            // Without the redemption tokens the API call can only fail: ask the user to redeem the codes by hand instead
            if (!$this->cookieUtils->canRedeemCodes($gameProfile->getAccount()?->getCookie())) {
                $this->manualCodeNotifier->notifyProfile($gameProfile, $openCodes, $gameService->getRedeemCodeInstructions(), $gameService->getRedemptionLink());
                continue;
            }

            foreach ($openCodes as $code) {
                $pendingKey = sprintf('pending_%d_%s', $profileId, $code->code);

                // 1. Already queued? (Temporary lock)
                if ($this->getCache()->hasItem($pendingKey)) {
                    continue;
                }

                // 2. Set the "queued" lock (30-minute safety TTL in case of worker crashes)
                $pendingItem = $this->getCache()->getItem($pendingKey);
                $pendingItem->set(true);
                $pendingItem->expiresAfter(1800);
                $this->getCache()->save($pendingItem);

                // Dispatch immediately: rate limiting is handled directly by the worker
                $this->bus->dispatch(
                    new CodeRedeemProfileMessage($profileId, new RedeemableCode()->setCode($code->code)->setRewards($code->rewards))
                );

                $this->totalDispatched++;
            }
        }
    }
}
