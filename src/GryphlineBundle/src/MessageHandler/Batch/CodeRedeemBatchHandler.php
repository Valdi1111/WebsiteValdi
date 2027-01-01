<?php

namespace App\GryphlineBundle\MessageHandler\Batch;

use App\GamesBundle\Exception\RedeemCodesException;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportAuthException;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;
use App\GryphlineBundle\Model\Code\GiftCodeOutcome;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasCodeRedemptionInterface;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\SkportAuthService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * "code_redeem" task: redeems the new codes for the active profiles with the "code_redeem" setting on, once per code and
 * profile, and tells each player in one message. The codes that no player could use any more (already used, expired...)
 * are remembered without a message.
 *
 * An account that has to log in again gets the codes to redeem by hand (ManualCodeNotifier). They are not remembered as
 * processed, so the site redeems them once the session works again.
 *
 * Nothing is thrown: what fails is logged. The run of 15 minutes later sends again the codes without an answer, and those
 * left to the player whose message did not leave.
 */
#[AsMessageHandler]
class CodeRedeemBatchHandler
{
    /** Keeps the run short and the message under the 25 fields of an embed: the next run takes the other codes */
    private const int MAX_CODES_PER_RUN = 10;

    /** The limit of Gryphline ("too many attempts") is not known: five codes sent at this pace were all answered */
    private const int SECONDS_AFTER_A_CODE = 2;

    /**
     * How long a refused login is not asked again. The renewal of the SKPort session can still work and clear the flag of
     * the account: without this pause the player would get "Session Expired" and "Session Restored" all day.
     */
    private const int REFUSED_LOGIN_SECONDS = 86400;

    /** A code left to a player that no notification can reach: it is sent again after this time */
    private const int UNTOLD_SECONDS = 86400;

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly GryphlineGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'gryphline.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly RedeemCodeNotifier $codes,
        private readonly ManualCodeNotifier $manualCodeNotifier,
        private readonly SkportAuthService $authService,
        private readonly GameProfileEmbedFactory $embedFactory,
        private readonly GamesNotifier $notificationService,
        #[Target('gryphline.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
        #[Target('gryphline')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getProcessedKey(int $profileId, string $code): string
    {
        return sprintf('processed_%d_%s', $profileId, rawurlencode($code));
    }

    public function __invoke(CodeRedeemBatchMessage $message): void
    {
        foreach ($this->locatorByGameBiz as $gameBiz => $game) {
            if (!$game instanceof HasCodeRedemptionInterface) {
                continue;
            }

            $profiles = $this->gameProfileRepository->findEligibleProfiles($message->getFeatureFlagField(), gameBiz: (string) $gameBiz);
            if ($profiles === []) {
                continue;
            }

            try {
                $codes = $this->codes->fetchCodes($game);
            } catch (RedeemCodesException $e) {
                $this->logger->warning(sprintf('Could not read the redeem codes of "%s": %s', $gameBiz, $e->getMessage()));
                continue;
            }

            foreach ($profiles as $profile) {
                try {
                    $this->redeemCodes($game, $profile, $codes);
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf('Could not redeem the codes of profile ID %d: %s', $profile->getId(), $e->getMessage()), ['exception' => $e]);
                }
            }
        }
    }

    /**
     * @param list<RedeemCode> $codes active codes of the game
     */
    private function redeemCodes(HasCodeRedemptionInterface $game, GryphlineGameProfile $profile, array $codes): void
    {
        $profileId = (int) $profile->getId();
        $newCodes = array_values(array_filter($codes, fn (RedeemCode $code): bool => !$this->cache->hasItem(self::getProcessedKey($profileId, $code->code))));
        if ($newCodes === []) {
            return;
        }

        try {
            $u8Token = $this->findU8Token($profile);
        } catch (SkportAuthException $e) {
            $this->logger->warning(sprintf('Redeem codes of profile ID %d: %s', $profileId, $e->getMessage()));

            return;
        }
        if ($u8Token === null) {
            $this->manualCodeNotifier->notifyProfile($this->cache, $profile, $newCodes, "The site cannot redeem codes until you log in to Gryphline again.\n" . $game->getRedeemCodeInstructions());

            return;
        }

        /** @var list<array{RedeemCode, GiftCodeAnswer}> $toTell */
        $toTell = [];
        foreach (array_slice($newCodes, 0, self::MAX_CODES_PER_RUN) as $code) {
            try {
                $answer = $game->redeemCode($profile, $u8Token, $code->code);
            } catch (SkportUnavailableException $e) {
                $this->logger->warning(sprintf('Redeem code %s of profile ID %d: %s', $code->code, $profileId, $e->getMessage()));
                break;
            }
            $this->logger->info(sprintf('Redeem code %s of profile ID %d: %s (%d)', $code->code, $profileId, $answer->message, $answer->code));

            if ($answer->code === GiftCodeAnswer::TOO_MANY_ATTEMPTS) {
                break;
            }
            if (in_array($answer->outcome, [GiftCodeOutcome::Redeemed, GiftCodeOutcome::Useless], true)) {
                $this->remember($profileId, $code);
            }
            if (in_array($answer->outcome, [GiftCodeOutcome::Redeemed, GiftCodeOutcome::ByHand], true)) {
                $toTell[] = [$code, $answer];
            }
            $this->clock->sleep(self::SECONDS_AFTER_A_CODE);
        }
        if ($toTell === []) {
            return;
        }

        $this->notify($game, $profile, $toTell);
        $isTold = $this->notificationService->isReachable($profile->getAccount()->getUser());
        foreach ($toTell as [$code, $answer]) {
            if ($answer->outcome === GiftCodeOutcome::ByHand) {
                $this->remember($profileId, $code, $isTold ? null : self::UNTOLD_SECONDS);
            }
        }
    }

    /**
     * @return string|null null when the account has to log in again
     *
     * @throws SkportAuthException when Gryphline does not give the token for another reason
     */
    private function findU8Token(GryphlineGameProfile $profile): ?string
    {
        $account = $profile->getAccount();
        // A new login changes the token, and with it the key
        $refused = $this->cache->getItem(sprintf('refused_login_%d_%s', $account->getId(), hash('sha256', (string) $account->getAccountToken())));
        if ($account->isTokenRefreshFailed() || $refused->isHit()) {
            return null;
        }

        try {
            return $this->authService->getEndfieldU8Token($account, $profile->getGameUid());
        } catch (SkportAuthException $e) {
            // The flag tells a refused login from an error of the other calls
            if (!$account->isTokenRefreshFailed()) {
                throw $e;
            }
            $this->cache->save($refused->set(true)->expiresAfter(self::REFUSED_LOGIN_SECONDS));

            return null;
        }
    }

    private function remember(int $profileId, RedeemCode $code, ?int $seconds = null): void
    {
        $this->cache->save($this->cache->getItem(self::getProcessedKey($profileId, $code->code))->set(true)->expiresAfter($seconds));
    }

    /**
     * @param list<array{RedeemCode, GiftCodeAnswer}> $answers
     */
    private function notify(HasCodeRedemptionInterface $game, GryphlineGameProfile $profile, array $answers): void
    {
        $refused = array_filter($answers, static fn (array $answer): bool => $answer[1]->outcome !== GiftCodeOutcome::Redeemed);
        $description = match (count($refused)) {
            0 => "Code Successfully Redeemed!\nThe rewards arrive in the in-game mail.",
            count($answers) => "Code Redeem Failed!\n" . $game->getRedeemCodeInstructions(),
            default => "Some codes were not redeemed.\n" . $game->getRedeemCodeInstructions(),
        };

        $embed = $this->embedFactory->create($profile, 'Code Redeem', $description);
        foreach ($answers as [$code, $answer]) {
            $lines = [sprintf('`%s`', $code->code), ...($code->rewards ?: ['Rewards unknown'])];
            if ($answer->outcome !== GiftCodeOutcome::Redeemed) {
                $lines[] = $answer->message;
            }
            $embed->addField('Code', implode("\n", $lines), $answer->outcome === GiftCodeOutcome::Redeemed ? '💰' : '⚠️');
        }

        $this->notificationService->sendToUser($profile->getAccount()->getUser(), $embed);
    }
}
