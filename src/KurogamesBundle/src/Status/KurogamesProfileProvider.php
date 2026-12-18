<?php

namespace App\KurogamesBundle\Status;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\GameAccountInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\GamesBundle\Model\Profile\AccountHealth;
use App\GamesBundle\Service\Profile\AbstractGameProfileProvider;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Kuro Games adapter of the cross-provider profile layer: game services by game biz, profiles of the user's
 * accounts, and the runtime account data the notes sections (stamina, dailies, weeklies) read the role data with.
 */
class KurogamesProfileProvider extends AbstractGameProfileProvider
{
    /**
     * Game biz => [slug, aliases].
     */
    private const array SLUGS = [
        'wuwa' => ['ww', ['wuwa', 'wuthering-waves']],
    ];

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly KurogamesAccountRepository $accountRepository,
        private readonly KurogamesGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'kurogames.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
    ) {
    }

    public function getKey(): string
    {
        return 'kurogames';
    }

    public function getProfileClass(): string
    {
        return KurogamesGameProfile::class;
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
        return KurogamesProfileSettings::all();
    }

    /**
     * An access token close to its expiry is routine (it is renewed from the auto token on the next call): only
     * a refused renewal needs the user.
     */
    public function getAccountHealth(GameAccountInterface $account): AccountHealth
    {
        if ($account instanceof KurogamesAccount && true === $account->isTokenRefreshFailed()) {
            return AccountHealth::problem('The Kuro Games session could not be refreshed: log in again on the site.');
        }

        return AccountHealth::ok();
    }

    protected function createGameDescriptors(): iterable
    {
        /** @var GameInterface $service */
        foreach ($this->locatorByGameBiz as $gameBiz => $service) {
            yield $this->describeGame((string) $gameBiz, $service->getGameName(), $service->getIcon(), self::SLUGS);
        }
    }

    protected function findProfile(int $profileId): ?KurogamesGameProfile
    {
        return $this->gameProfileRepository->find($profileId);
    }

    protected function findGameService(GameProfileInterface $profile): ?GameInterface
    {
        $gameBiz = $profile->getGameBiz();

        return null !== $gameBiz && $this->locatorByGameBiz->has($gameBiz) ? $this->locatorByGameBiz->get($gameBiz) : null;
    }

    /**
     * Same runtime data as the profile task handlers: the game service asks the session service for an oauth code
     * on each read of the role data, so nothing is resolved here (no API call).
     */
    protected function createAccountData(GameProfileInterface $profile, object $gameService): RuntimeAccountDataInterface
    {
        if (!$profile instanceof KurogamesGameProfile) {
            throw new \RuntimeException(\sprintf('Expected a %s, got %s.', KurogamesGameProfile::class, $profile::class));
        }

        return new RuntimeAccountData()->setGameProfile($profile);
    }
}
