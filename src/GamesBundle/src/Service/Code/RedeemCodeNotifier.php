<?php

namespace App\GamesBundle\Service\Code;

use App\GamesBundle\Exception\RedeemCodesException;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the redeem codes of a game (fetchCodes(), also for the automatic redemption of GryphlineBundle). For the games
 * whose codes the site does not redeem, it notifies them with the rules of ManualCodeNotifier: each provider gives its own
 * pool of the codes already notified.
 */
class RedeemCodeNotifier
{
    public function __construct(
        #[Target('games.redeemable_codes.client')]
        private readonly HttpClientInterface $redeemableCodesClient,
        private readonly ManualCodeNotifier $manualCodeNotifier,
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
    public function notifyGames(iterable $games, \Closure $findProfiles, CacheItemPoolInterface $cache, LoggerInterface $logger): void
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
                $codes = $this->fetchCodes($game);
            } catch (RedeemCodesException $e) {
                $logger->warning(\sprintf('Could not read the redeem codes of "%s": %s', $gameBiz, $e->getMessage()));

                continue;
            }
            if ([] === $codes) {
                continue;
            }

            try {
                $sent = $this->notifyProfiles($cache, $game, $profiles, $codes);
                $logger->info(\sprintf('%d active redeem code(s) of "%s", %d notification(s) sent.', \count($codes), $gameBiz, $sent));
            } catch (\Throwable $e) {
                $logger->error(\sprintf('Could not notify the redeem codes of "%s": %s', $gameBiz, $e->getMessage()), ['exception' => $e]);
            }
        }
    }

    /**
     * Active codes of the game: a list of {"code": "...", "rewards": ["...", ...]}.
     *
     * @return list<RedeemCode>
     *
     * @throws RedeemCodesException
     */
    public function fetchCodes(HasCodeNotificationsInterface $game): array
    {
        try {
            $body = $this->redeemableCodesClient->request(Request::METHOD_GET, $game->getRedeemCodesPath())->toArray();
        } catch (HttpClientExceptionInterface) {
            throw new RedeemCodesException('The redeem codes source could not be reached.');
        }

        if (!array_is_list($body)) {
            throw new RedeemCodesException('The redeem codes source returned malformed data.');
        }

        $codes = [];
        foreach ($body as $row) {
            $code = \is_array($row) && \is_string($row['code'] ?? null) ? trim($row['code']) : '';
            if ('' === $code) {
                continue;
            }

            $rewards = \is_array($row['rewards'] ?? null) ? $row['rewards'] : [];
            $codes[$code] = new RedeemCode($code, array_values(array_filter($rewards, static fn (mixed $reward): bool => \is_string($reward) && '' !== trim($reward))));
        }

        return array_values($codes);
    }

    /**
     * Sends the codes the profiles were not told about yet, then remembers them.
     *
     * @param iterable<GameProfileInterface> $profiles profiles of the game
     * @param list<RedeemCode>               $codes
     *
     * @return int number of messages
     */
    public function notifyProfiles(CacheItemPoolInterface $cache, HasCodeNotificationsInterface $game, iterable $profiles, array $codes): int
    {
        return $this->manualCodeNotifier->notifyProfiles($cache, $profiles, $codes, $game->getRedeemCodeInstructions());
    }
}
