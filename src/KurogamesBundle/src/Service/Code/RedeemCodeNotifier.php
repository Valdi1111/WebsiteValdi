<?php

namespace App\KurogamesBundle\Service\Code;

use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the redeem codes of a game that can only be redeemed in game (no web redemption for the global accounts of
 * Kuro), and notifies them with the rules of ManualCodeNotifier. The codes already notified are in
 * kurogames.code_notifications.cache, which never expires: some codes stay active for years.
 */
class RedeemCodeNotifier
{
    public function __construct(
        #[Target('kurogames.redeemable_codes.client')]
        private readonly HttpClientInterface $redeemableCodesClient,
        #[Target('kurogames.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly ManualCodeNotifier $manualCodeNotifier,
    ) {
    }

    /**
     * Active codes of the game: a list of {"code": "...", "rewards": ["...", ...]}.
     *
     * @return list<RedeemCode>
     *
     * @throws KurogamesUnavailableException when the source cannot be reached
     * @throws KurogamesException            when the answer is not a list of codes
     */
    public function fetchCodes(HasCodeNotificationsInterface $game): array
    {
        try {
            $body = $this->redeemableCodesClient->request(Request::METHOD_GET, $game->getRedeemCodesPath())->toArray();
        } catch (HttpClientExceptionInterface) {
            throw new KurogamesUnavailableException('The redeem codes source could not be reached.');
        }

        if (!array_is_list($body)) {
            throw new KurogamesException('The redeem codes source returned malformed data.');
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
     * @param iterable<KurogamesGameProfile> $profiles profiles of the game
     * @param list<RedeemCode>               $codes
     *
     * @return int number of messages
     */
    public function notifyProfiles(HasCodeNotificationsInterface $game, iterable $profiles, array $codes): int
    {
        return $this->manualCodeNotifier->notifyProfiles($this->cache, $profiles, $codes, $game->getRedeemCodeInstructions());
    }
}
