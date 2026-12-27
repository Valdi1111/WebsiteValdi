<?php

namespace App\ElementagamesBundle\Status;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\GamesBundle\Model\Game\GameAccountInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\GamesBundle\Model\Profile\AccountHealth;
use App\GamesBundle\Service\Profile\AbstractGameProfileProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Elementa Games adapter of the cross-provider profile layer: game services by game biz and profiles of the user's
 * accounts. There is no game API data (no notes), so the context has no runtime account data: no section that reads
 * the game API supports these profiles, which still show up in summaries.
 */
class ElementagamesProfileProvider extends AbstractGameProfileProvider
{
    /**
     * Game biz => [slug, aliases].
     */
    private const array SLUGS = [
        'sp' => ['sp', ['silver-palace', 'silverpalace']],
    ];

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly ElementagamesAccountRepository $accountRepository,
        private readonly ElementagamesGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'elementagames.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getKey(): string
    {
        return 'elementagames';
    }

    public function getProfileClass(): string
    {
        return ElementagamesGameProfile::class;
    }

    public function findProfilesOf(User $user): array
    {
        $profiles = [];
        foreach ($this->accountRepository->findBy(['user' => $user], ['id' => 'ASC']) as $account) {
            foreach ($account->getGameProfiles() as $profile) {
                $profiles[] = $profile;
            }
        }

        return self::activeInOrder($profiles);
    }

    public function getSettings(): array
    {
        return ElementagamesProfileSettings::all();
    }

    /**
     * The session lasts 30 days from the last login or keep-alive (weekly task): it is a problem once Elementa refused
     * it or once it is past its expiry.
     */
    public function getAccountHealth(GameAccountInterface $account): AccountHealth
    {
        if (!$account instanceof ElementagamesAccount) {
            return AccountHealth::ok();
        }

        if ($account->isTokenRefreshFailed() === true) {
            return AccountHealth::problem('The Elementa Games session is no longer valid: log in again on the site.');
        }

        $expiresAt = $account->getTokenExpiresAt();
        if ($expiresAt !== null && $expiresAt < $this->clock->now()) {
            return AccountHealth::problem('The Elementa Games session has expired: log in again on the site.');
        }

        return $expiresAt !== null ? AccountHealth::validUntil('The Elementa Games session', $expiresAt, $this->clock->now()) : AccountHealth::ok();
    }

    protected function createGameDescriptors(): iterable
    {
        /** @var GameInterface $service */
        foreach ($this->locatorByGameBiz as $gameBiz => $service) {
            yield $this->describeGame((string) $gameBiz, $service->getGameName(), $service->getIcon(), self::SLUGS);
        }
    }

    protected function findProfile(int $profileId): ?ElementagamesGameProfile
    {
        return $this->gameProfileRepository->find($profileId);
    }

    protected function findGameService(GameProfileInterface $profile): ?GameInterface
    {
        $gameBiz = $profile->getGameBiz();

        return $gameBiz !== null && $this->locatorByGameBiz->has($gameBiz) ? $this->locatorByGameBiz->get($gameBiz) : null;
    }

    protected function createAccountData(GameProfileInterface $profile, object $gameService): ?RuntimeAccountDataInterface
    {
        return null;
    }
}
