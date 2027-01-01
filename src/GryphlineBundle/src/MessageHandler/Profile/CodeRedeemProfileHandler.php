<?php

namespace App\GryphlineBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportAuthException;
use App\GryphlineBundle\Exception\SkportUnavailableException;
use App\GryphlineBundle\Message\Profile\CodeRedeemProfileMessage;
use App\GryphlineBundle\Model\Code\GiftCodeAnswer;
use App\GryphlineBundle\Model\Code\GiftCodeOutcome;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasCodeRedemptionInterface;
use App\GryphlineBundle\Model\RuntimeAccountData;
use App\GryphlineBundle\Service\Code\RedemptionMemory;
use App\GryphlineBundle\Service\SkportAuthService;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Redeems the codes of a message and tells the player in one notification. The codes that no player could use any more
 * (already used, expired...) are remembered without a notification.
 *
 * An account that has to log in again gets the codes to redeem by hand (ManualCodeNotifier). They are not remembered as
 * processed, so the site redeems them once the session works again.
 *
 * A Gryphline that does not answer is logged, not thrown: the batch of 15 minutes later sends the codes again.
 *
 * @extends AbstractProfileTaskMessageHandler<CodeRedeemProfileMessage>
 */
#[AsMessageHandler]
class CodeRedeemProfileHandler extends AbstractProfileTaskMessageHandler
{
    /** Keeps the redemption short and its notification under the 25 fields of an embed: the next batch takes the others */
    private const int MAX_CODES = 10;

    /** The limit of Gryphline ("too many attempts") is not known: five codes sent at this pace were all answered */
    private const int SECONDS_AFTER_A_CODE = 2;

    /**
     * How long a refused login is not asked again. The renewal of the SKPort session can still work and clear the flag of
     * the account: without this pause the player would get "Session Expired" and "Session Restored" all day.
     */
    private const int REFUSED_LOGIN_SECONDS = 86400;

    /** A code left to a player that no notification can reach: it is sent again after this time */
    private const int UNTOLD_SECONDS = 86400;

    private RedemptionMemory $memory;

    private ManualCodeNotifier $manualCodeNotifier;

    private SkportAuthService $authService;

    private GameProfileEmbedFactory $embedFactory;

    private CacheItemPoolInterface $cache;

    private ClockInterface $clock;

    #[Required]
    public function setRedemptionServices(
        RedemptionMemory $memory,
        ManualCodeNotifier $manualCodeNotifier,
        SkportAuthService $authService,
        GameProfileEmbedFactory $embedFactory,
        #[Target('gryphline.code_notifications.cache')]
        CacheItemPoolInterface $cache,
        ClockInterface $clock,
    ): void {
        $this->memory = $memory;
        $this->manualCodeNotifier = $manualCodeNotifier;
        $this->authService = $authService;
        $this->embedFactory = $embedFactory;
        $this->cache = $cache;
        $this->clock = $clock;
    }

    public function __invoke(CodeRedeemProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void {
        if (!$gameService instanceof HasCodeRedemptionInterface) {
            return;
        }

        $profile = $accountData->getGameProfile();
        $this->memory->removeQueued((int) $profile->getId());
        // Messages of the same profile can wait together when no worker reads the queue
        $codes = $this->memory->findNew((int) $profile->getId(), $message->getCodes());
        if ($codes !== []) {
            $this->redeemCodes($gameService, $profile, $codes);
        }
    }

    /**
     * @param list<RedeemCode> $codes
     */
    private function redeemCodes(HasCodeRedemptionInterface $game, GryphlineGameProfile $profile, array $codes): void
    {
        $profileId = (int) $profile->getId();

        try {
            $u8Token = $this->findU8Token($profile);
        } catch (SkportAuthException $e) {
            $this->logger->warning(sprintf('Redeem codes of profile ID %d: %s', $profileId, $e->getMessage()));

            return;
        }
        if ($u8Token === null) {
            $this->manualCodeNotifier->notifyProfile($this->cache, $profile, $codes, "The site cannot redeem codes until you log in to Gryphline again.\n" . $game->getRedeemCodeInstructions());

            return;
        }

        /** @var list<array{RedeemCode, GiftCodeAnswer}> $toTell */
        $toTell = [];
        foreach (array_slice($codes, 0, self::MAX_CODES) as $code) {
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
                $this->memory->addProcessed($profileId, $code);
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
                $this->memory->addProcessed($profileId, $code, $isTold ? null : self::UNTOLD_SECONDS);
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
