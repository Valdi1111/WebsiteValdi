<?php

namespace App\HoyoverseBundle\Service\Code;

use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\CodeRedeemerInterface;
use App\GamesBundle\Model\Code\CodeRedeemResult;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\CodeRedeemFailedException;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasAutoCodeRedemptionInterface;
use App\HoyoverseBundle\Model\RedeemableCode;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Codes typed by the user, for the games with a web redemption (Genshin Impact, Honkai: Star Rail, Zenless Zone Zero).
 *
 * The code is not looked up among the ones already processed: some of them failed (game level too low, not active yet), and
 * the user may want to try them again. Only a code that HoYoverse accepts is saved: a refused one could stop the automatic
 * task from trying it.
 */
class HoyoverseCodeRedeemer implements CodeRedeemerInterface
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameId
     */
    public function __construct(
        #[AutowireLocator(services: 'hoyoverse.game.id', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameId,
        private readonly HoyolabCookieUtilsService $cookieUtils,
        private readonly CodeRedeemThrottle $throttle,
        private readonly RedeemedCodes $redeemedCodes,
    ) {
    }

    public function supports(GameProfileInterface $profile): bool
    {
        return $profile instanceof HoyoverseGameProfile && $this->findGameService($profile) !== null;
    }

    public function redeem(GameProfileInterface $profile, string $code): CodeRedeemResult
    {
        $gameService = $profile instanceof HoyoverseGameProfile ? $this->findGameService($profile) : null;
        if ($gameService === null) {
            throw new \InvalidArgumentException('The codes of this game profile cannot be redeemed.');
        }

        $cookie = $this->cookieUtils->tryParseCookie($profile->getAccount()?->getCookie());
        if ($cookie === null || !$cookie->canRedeemCodes()) {
            return CodeRedeemResult::refused(sprintf(
                'Code redemption is not configured for this account. [Redeem it by hand](%s?code=%s)',
                $gameService->getRedemptionLink(),
                $code,
            ));
        }

        try {
            $this->throttle->redeem(
                $gameService,
                new RuntimeAccountData()->setParsedCookie($cookie)->setGameProfile($profile),
                new RedeemableCode()->setCode($code),
            );
        } catch (CodeRedeemFailedException $e) {
            // Never the message of the exception itself: a network error holds the URL, with the UID
            return CodeRedeemResult::refused(match (true) {
                $e->isMaintenance() => 'The game is in maintenance, try again later.',
                $e->getHoyolabRetcode() === null => 'HoYoverse could not be reached, try again later.',
                default => $e->getHoyolabMessage() ?: sprintf('HoYoverse refused the code (%d).', $e->getHoyolabRetcode()),
            });
        }

        $this->redeemedCodes->record($profile, new RedeemCode($code), CodeOutcome::Redeemed, 0);

        return CodeRedeemResult::redeemed('Code redeemed: the rewards arrive in the in-game mail.');
    }

    private function findGameService(HoyoverseGameProfile $profile): (GameInterface&HasAutoCodeRedemptionInterface)|null
    {
        $gameId = $profile->getGameId();
        $gameService = $gameId !== null && $this->locatorByGameId->has($gameId) ? $this->locatorByGameId->get($gameId) : null;

        return $gameService instanceof GameInterface && $gameService instanceof HasAutoCodeRedemptionInterface ? $gameService : null;
    }
}
