<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\KurogamesBundle\Message\Batch\CodeRedeemBatchMessage;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Code\RedeemCodeNotifier;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * "code_redeem" task: reads the active codes of each game once, then tells every active profile with the
 * "code_redeem" setting on about the codes it has not seen (rules and first run: RedeemCodeNotifier).
 *
 * Nothing is thrown: a failed read or a failed send is logged, and the run of 15 minutes later tries again
 * (profiles already notified are not notified twice).
 */
#[AsMessageHandler]
class CodeRedeemBatchHandler
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly KurogamesGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'kurogames.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly RedeemCodeNotifier $notifier,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(CodeRedeemBatchMessage $message): void
    {
        foreach ($this->locatorByGameBiz as $gameBiz => $game) {
            if (!$game instanceof HasCodeNotificationsInterface) {
                continue;
            }

            try {
                $codes = $this->notifier->fetchCodes($game);
            } catch (\Throwable $e) {
                $this->logger->warning(\sprintf('Batch [%s]: could not read the redeem codes of "%s": %s', static::class, $gameBiz, $e->getMessage()));

                continue;
            }
            if ([] === $codes) {
                continue;
            }

            $notified = 0;
            foreach ($this->gameProfileRepository->findEligibleProfiles($message->getFeatureFlagField(), gameBiz: (string) $gameBiz) as $profile) {
                try {
                    $notified += $this->notifier->notifyProfile($game, $profile, $codes);
                } catch (\Throwable $e) {
                    $this->logger->error(\sprintf('Batch [%s]: could not notify the redeem codes to profile ID %d: %s', static::class, (int) $profile->getId(), $e->getMessage()), ['exception' => $e]);
                }
            }

            $this->logger->info(\sprintf('Batch [%s]: %d active code(s) of "%s", %d notification(s) of a code sent.', static::class, \count($codes), $gameBiz, $notified));
        }
    }
}
