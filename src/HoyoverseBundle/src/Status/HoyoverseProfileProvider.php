<?php

namespace App\HoyoverseBundle\Status;

use App\GamesBundle\Model\Endgame\EndgameDefinition;
use App\GamesBundle\Model\Game\HasEndgamesInterface;
use App\GamesBundle\Model\Game\GameAccountInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Profile\AccountHealth;
use App\GamesBundle\Service\Profile\AbstractGameProfileProvider;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Exception\ConfigurationException;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * HoYoverse games in the cross-provider layer: one game per service of the hoyoverse.game.biz locator, profiles of
 * the user's HoYoLAB accounts, runtime account data from the parsed account cookie.
 */
class HoyoverseProfileProvider extends AbstractGameProfileProvider
{
    protected const array SLUGS = [
        'hk4e_global' => ['gi', ['genshin', 'genshin-impact']],
        'hkrpg_global' => ['hsr', ['starrail', 'star-rail', 'honkai-star-rail']],
        'nap_global' => ['zzz', ['zenless', 'zenless-zone-zero']],
        'bh3_global' => ['hi3', ['bh3', 'honkai-impact-3rd']],
        'nxx_global' => ['tot', ['tears-of-themis']],
    ];

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        HoyoverseAccountRepository $accountRepository,
        HoyoverseGameProfileRepository $gameProfileRepository,
        private readonly HoyolabCookieUtilsService $cookieUtils,
        #[AutowireLocator(services: 'hoyoverse.game.biz', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameBiz,
        /** @var array<string, array<string, array{days_before_end: int}>> game key => mode key => window */
        #[Autowire(param: 'hoyoverse.endgames_reminder')]
        private readonly array $endgamesReminder = [],
        private readonly HoyoverseServerTimezoneResolver $serverTimezoneResolver = new HoyoverseServerTimezoneResolver(),
    ) {
        parent::__construct($accountRepository, $gameProfileRepository, $locatorByGameBiz);
    }

    public function getEndgameDaysBeforeEnd(HasEndgamesInterface $game, EndgameDefinition $mode): int
    {
        return $this->endgamesReminder[$game::getEndgamesConfigKey()][$mode->key]['days_before_end'] ?? parent::getEndgameDaysBeforeEnd($game, $mode);
    }

    public function getKey(): string
    {
        return 'hoyoverse';
    }

    public function getProfileClass(): string
    {
        return HoyoverseGameProfile::class;
    }

    public function getSettings(): array
    {
        return HoyoverseProfileSettings::all();
    }

    public function getAccountHealth(GameAccountInterface $account): AccountHealth
    {
        if ($account instanceof HoyoverseAccount && $account->isCookieRefreshFailed() === true) {
            return AccountHealth::problem('The HoYoLAB session has expired: log in again on the site.');
        }

        return AccountHealth::ok();
    }

    public function getServerTimezone(GameProfileInterface $profile): \DateTimeZone
    {
        return $profile instanceof HoyoverseGameProfile ? $this->serverTimezoneResolver->getServerTimezoneForProfile($profile) : new \DateTimeZone('UTC');
    }

    /**
     * HoYoverse game services have no icon.
     */
    protected function getGameIconUrl(object $gameService): ?string
    {
        return null;
    }

    protected function createAccountData(GameProfileInterface $profile, object $gameService): RuntimeAccountData
    {
        if (!$profile instanceof HoyoverseGameProfile) {
            throw new \RuntimeException(sprintf('Expected a %s, got %s.', HoyoverseGameProfile::class, $profile::class));
        }

        // Named by account only, as in the profile task handlers: the cookie must never reach the logs
        $account = $profile->getAccount();
        $parsedCookie = $this->cookieUtils->tryParseCookie($account?->getCookie())
            ?? throw ConfigurationException::invalidCookie($account?->getId());

        return new RuntimeAccountData()
            ->setParsedCookie($parsedCookie)
            ->setGameProfile($profile);
    }
}
