<?php

namespace App\PerfectworldBundle\Status;

use App\GamesBundle\Model\Game\GameAccountInterface;
use App\GamesBundle\Model\Profile\AccountHealth;
use App\GamesBundle\Service\Profile\AbstractGameProfileProvider;
use App\PerfectworldBundle\Entity\PerfectworldAccount;
use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use App\PerfectworldBundle\Model\Game\GameInterface;
use App\PerfectworldBundle\Repository\PerfectworldAccountRepository;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Perfect World adapter of the cross-provider profile layer: game services by game biz and profiles of the user's
 * accounts. There is no game API data (no notes) yet, so the context has no runtime account data: no section that
 * reads the game API supports these profiles, which still show up in summaries.
 */
class PerfectworldProfileProvider extends AbstractGameProfileProvider
{
    protected const array SLUGS = [
        'nte' => ['nte', ['neverness-to-everness']],
    ];

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        PerfectworldAccountRepository $accountRepository,
        PerfectworldGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'perfectworld.game.biz', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameBiz,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct($accountRepository, $gameProfileRepository, $locatorByGameBiz);
    }

    public function getKey(): string
    {
        return 'perfectworld';
    }

    public function getProfileClass(): string
    {
        return PerfectworldGameProfile::class;
    }

    public function getSettings(): array
    {
        return PerfectworldProfileSettings::all();
    }

    /**
     * The SDK token has no refresh: once rejected or past its expiry (30 days after login), the user must log in
     * again, as the account card on the site says. The expiry is read at login on a best-effort basis and may be
     * unknown (null), which is not a problem.
     */
    public function getAccountHealth(GameAccountInterface $account): AccountHealth
    {
        if (!$account instanceof PerfectworldAccount) {
            return AccountHealth::ok();
        }

        $expiresAt = $account->getTokenExpiresAt();
        if ($account->isTokenInvalid() === true || ($expiresAt !== null && $expiresAt < $this->clock->now())) {
            return AccountHealth::problem('The Perfect World session has expired: log in again on the site.');
        }

        return $expiresAt !== null ? AccountHealth::validUntil('The Perfect World session', $expiresAt, $this->clock->now()) : AccountHealth::ok();
    }
}
