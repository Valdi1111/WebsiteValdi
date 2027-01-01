<?php

namespace App\GamesBundle\Service\Code;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Exception\RedeemCodesException;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the redeem codes of a game and keeps them in the database (readCodes(), also for the providers that redeem them).
 * For the games whose codes the site does not redeem, it notifies them with the rules of ManualCodeNotifier.
 */
class RedeemCodeNotifier
{
    /**
     * Honkai: Star Rail rewards that the source only knows by their icon, to remove once it is fixed:
     * https://github.com/torikushiii/OpenGachaCodes/issues/2
     */
    private const array REWARD_ICONS = [
        'Unknown reward (77cb5426637574ba524ac458fa963da0_6409817950389238658)' => 'Stellar Jade',
        'Unknown reward (7cb0e487e051f177d3f41de8d4bbc521_2556290033227986328)' => 'Refined Aether',
        'Unknown reward (508229a94e4fa459651f64c1cd02687a_6307505132287490837)' => "Traveler's Guide",
        'Unknown reward (0b12bdf76fa4abc6b4d1fdfc0fb4d6f5_4521150989210768295)' => 'Credit',
    ];

    /** The column of the database. The longest code seen has 19 characters */
    private const int MAX_CODE_LENGTH = 64;

    public function __construct(
        #[Target('games.redeemable_codes.client')]
        private readonly HttpClientInterface $redeemableCodesClient,
        private readonly GameCodes $gameCodes,
        private readonly ManualCodeNotifier $manualCodeNotifier,
        private readonly GameProfileRegistry $profiles,
    ) {
    }

    /**
     * "code_redeem" task of a provider: reads the codes of each game once, when a profile needs them, then notifies its
     * profiles.
     *
     * Nothing is thrown: a failed read or a failed send is logged, and the next run tries again.
     *
     * @param iterable<string, object>                        $games        game services of the provider by game biz
     * @param \Closure(string): iterable<GameProfileInterface> $findProfiles active profiles of a game biz with the setting on
     */
    public function notifyGames(iterable $games, \Closure $findProfiles, LoggerInterface $logger): void
    {
        foreach ($games as $gameBiz => $game) {
            if (!$game instanceof HasCodeNotificationsInterface) {
                continue;
            }

            $profiles = [...$findProfiles((string) $gameBiz)];
            if ([] === $profiles) {
                continue;
            }

            try {
                $codes = $this->readCodes($game, $profiles[0]);
                $sent = $this->manualCodeNotifier->announce($profiles, $codes, $game->getRedeemCodeInstructions());
                $logger->info(\sprintf('%d active redeem code(s) of "%s", %d notification(s) sent.', \count($codes), $gameBiz, $sent));
            } catch (RedeemCodesException $e) {
                $logger->warning(\sprintf('Could not read the redeem codes of "%s": %s', $gameBiz, $e->getMessage()), ['exception' => $e]);
            } catch (\Throwable $e) {
                $logger->error(\sprintf('Could not save or notify the redeem codes of "%s": %s', $gameBiz, $e->getMessage()), ['exception' => $e]);
            }
        }
    }

    /**
     * Reads the active codes of the game and saves them.
     *
     * @param GameProfileInterface $profile    any profile of the game
     * @param bool                 $inCapitals for a publisher that accepts any case and writes its codes in capitals
     *
     * @return list<GameCode>
     *
     * @throws RedeemCodesException
     */
    public function readCodes(HasCodeNotificationsInterface $game, GameProfileInterface $profile, bool $inCapitals = false): array
    {
        $slug = $this->profiles->describe($profile)?->slug ?? throw new RedeemCodesException('The game has no slug.');

        $codes = $this->fetchCodes($game);
        if ($inCapitals) {
            $codes = array_map(static fn (RedeemCode $code): RedeemCode => new RedeemCode(mb_strtoupper($code->code), $code->rewards), $codes);
        }

        return $this->gameCodes->update($slug, $codes);
    }

    /**
     * Active codes of the game: a list of {"code": "...", "rewards": ["...", ...]}, or an object with this list in "active".
     *
     * @return list<RedeemCode>
     *
     * @throws RedeemCodesException
     */
    public function fetchCodes(HasCodeNotificationsInterface $game): array
    {
        try {
            $body = $this->redeemableCodesClient->request(Request::METHOD_GET, $game->getRedeemCodesPath())->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new RedeemCodesException('The redeem codes source could not be reached.', previous: $e);
        }

        $rows = $body['active'] ?? $body;
        if (!\is_array($rows) || !array_is_list($rows)) {
            throw new RedeemCodesException('The redeem codes source returned malformed data.');
        }

        $codes = [];
        foreach ($rows as $row) {
            $code = \is_array($row) && \is_string($row['code'] ?? null) ? trim($row['code']) : '';
            if ('' === $code || mb_strlen($code) > self::MAX_CODE_LENGTH) {
                continue;
            }

            $rewards = \is_array($row['rewards'] ?? null) ? $row['rewards'] : [];
            $codes[RedeemCode::key($code)] = new RedeemCode($code, array_values(array_map(self::nameReward(...), array_filter($rewards, static fn (mixed $reward): bool => \is_string($reward) && '' !== trim($reward)))));
        }

        return array_values($codes);
    }

    private static function nameReward(string $reward): string
    {
        // An icon that is not known either is only "Unknown reward x4"
        return (string) preg_replace('/^Unknown reward \([^)]*\)/', 'Unknown reward', strtr($reward, self::REWARD_ICONS));
    }
}
