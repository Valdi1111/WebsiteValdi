<?php

namespace App\GamesBundle\Service\Profile;

use App\GamesBundle\Model\Endgame\EndgameDefinition;
use App\GamesBundle\Model\Game\HasEndgamesInterface;
use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\GamesBundle\Model\Profile\GameDescriptor;
use App\GamesBundle\Model\Profile\GameProfileContext;
use App\GamesBundle\Model\Profile\GameProfileProviderInterface;
use App\GamesBundle\Model\Profile\GameProfileRef;
use Doctrine\ORM\EntityRepository;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Shared part of the provider adapters: the profiles and the game services of the provider, game descriptors by game
 * biz, ownership by user id, profile order and the context. A provider supplies its repositories, its game services and
 * their slugs, the health of an account and, when it reads an API, its runtime account data.
 */
abstract class AbstractGameProfileProvider implements GameProfileProviderInterface
{
    /**
     * Game biz => [slug, aliases]. A game service missing here gets a slug derived from its name.
     *
     * @var array<string, array{0: string, 1?: list<string>}>
     */
    protected const array SLUGS = [];

    /** @var array<string, GameDescriptor>|null */
    private ?array $games = null;

    /**
     * @param EntityRepository                   $accountRepository     accounts with a user and game profiles
     * @param EntityRepository                   $gameProfileRepository
     * @param ServiceCollectionInterface<object> $locatorByGameBiz      game services of the provider
     */
    public function __construct(
        private readonly EntityRepository $accountRepository,
        private readonly EntityRepository $gameProfileRepository,
        private readonly ServiceCollectionInterface $locatorByGameBiz,
    ) {
    }

    /**
     * @return iterable<GameDescriptor> one per game service of the provider, in the order of the locator
     */
    protected function createGameDescriptors(): iterable
    {
        foreach ($this->locatorByGameBiz as $gameBiz => $gameService) {
            yield $this->describeGame((string) $gameBiz, $gameService->getGameName(), $this->getGameIconUrl($gameService), static::SLUGS);
        }
    }

    protected function getGameIconUrl(object $gameService): ?string
    {
        return $gameService->getIcon();
    }

    /**
     * Profile with this id, whoever owns it; null when it does not exist.
     */
    protected function findProfile(int $profileId): ?GameProfileInterface
    {
        return $this->gameProfileRepository->find($profileId);
    }

    /**
     * Game service of the profile, or null when the provider has none for its game.
     */
    protected function findGameService(GameProfileInterface $profile): ?object
    {
        $gameBiz = $profile->getGameBiz();

        return $gameBiz !== null && $this->locatorByGameBiz->has($gameBiz) ? $this->locatorByGameBiz->get($gameBiz) : null;
    }

    /**
     * Runtime account data the game service reads the API with, or null for a provider without API data.
     */
    protected function createAccountData(GameProfileInterface $profile, object $gameService): ?RuntimeAccountDataInterface
    {
        return null;
    }

    public function getEndgameDaysBeforeEnd(HasEndgamesInterface $game, EndgameDefinition $mode): int
    {
        return $mode->defaultDaysBeforeEnd;
    }

    /**
     * For the games whose profiles store the time zone of their server. Where getParsedTimezone() is a key of the
     * configured time zones, those of the reminders, the provider overrides it.
     */
    public function getServerTimezone(GameProfileInterface $profile): \DateTimeZone
    {
        return new \DateTimeZone($profile->getParsedTimezone() ?? 'UTC');
    }

    public function getGames(): array
    {
        if ($this->games === null) {
            $this->games = [];
            foreach ($this->createGameDescriptors() as $game) {
                $this->games[$game->gameBiz] = $game;
            }
        }

        return $this->games;
    }

    public function describe(GameProfileInterface $profile): ?GameDescriptor
    {
        $gameBiz = $profile->getGameBiz();

        return $gameBiz !== null ? $this->getGames()[$gameBiz] ?? null : null;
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

    public function findProfileOf(User $user, int $profileId): ?GameProfileInterface
    {
        $profile = $this->findProfile($profileId);

        return $profile !== null && self::isOwnedBy($profile, $user) ? $profile : null;
    }

    public function createContext(GameProfileInterface $profile, bool $fresh = false): GameProfileContext
    {
        $game = $this->describe($profile);
        $gameService = $this->findGameService($profile);
        if ($game === null || $gameService === null || $profile->getId() === null) {
            throw new \RuntimeException(sprintf('No %s game service for game "%s".', $this->getKey(), $profile->getGameBiz() ?? '?'));
        }

        return new GameProfileContext(
            profile: $profile,
            ref: new GameProfileRef($this->getKey(), $profile->getId()),
            game: $game,
            gameService: $gameService,
            accountData: $this->createAccountData($profile, $gameService),
            fresh: $fresh,
        );
    }

    /**
     * Descriptor of a game, with the slug and aliases of the provider's map or, for a game missing from it, a slug
     * derived from its name: a new game service still shows up.
     *
     * @param array<string, array{0: string, 1?: list<string>}> $slugs game biz => [slug, aliases]
     */
    protected function describeGame(string $gameBiz, string $name, ?string $iconUrl, array $slugs): GameDescriptor
    {
        return new GameDescriptor(
            provider: $this->getKey(),
            gameBiz: $gameBiz,
            slug: $slugs[$gameBiz][0] ?? GameDescriptor::slugify($name),
            name: $name,
            iconUrl: $iconUrl,
            aliases: $slugs[$gameBiz][1] ?? [],
        );
    }

    /**
     * Owners are compared by id, as GameAccountOwnerVoter does: the user of a chat request is not the instance
     * Doctrine loaded with the account.
     */
    protected static function isOwnedBy(GameProfileInterface $profile, User $user): bool
    {
        $owner = $profile->getAccount()?->getUser();

        return $owner !== null && $owner->getId() !== null && $owner->getId() === $user->getId();
    }

    /**
     * @param iterable<GameProfileInterface> $profiles
     * @return list<GameProfileInterface> the active ones, by account id then profile id
     */
    protected static function activeInOrder(iterable $profiles): array
    {
        $active = [];
        foreach ($profiles as $profile) {
            if ($profile->isActive()) {
                $active[] = $profile;
            }
        }

        usort($active, static fn (GameProfileInterface $a, GameProfileInterface $b): int =>
            [$a->getAccount()?->getId() ?? 0, $a->getId() ?? 0] <=> [$b->getAccount()?->getId() ?? 0, $b->getId() ?? 0]);

        return $active;
    }
}
