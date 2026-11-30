<?php

namespace App\KurogamesBundle\Service\Code;

use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Code\RedeemCode;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Notifies the redeem codes of a game that can only be redeemed in game (no web redemption for the global
 * accounts of Kuro), like the manual-only games of HoYoverse.
 *
 * Each profile is told about each code once: "manual_notified_{profile}_{code}" in kurogames.code_notifications.cache,
 * which never expires (some codes stay active for years).
 * - The keys are per profile, and saved right after the notification of that profile is sent: a failed send or a
 *   retried message never notifies again the profiles already done.
 * - The codes a profile has not seen yet go in ONE notification. So the first run (and a profile added later, or
 *   one that turns the setting on) gets a single message listing the codes active at that time, as the manual-only
 *   games of HoYoverse notify the active codes on their first run: nothing is silently marked as seen, because a
 *   long-lived code is still worth redeeming.
 */
class RedeemCodeNotifier
{
    /** Embeds hold 25 fields: 3 of the profile header, one per code */
    private const int MAX_CODES_PER_NOTIFICATION = 20;

    public function __construct(
        #[Target('kurogames.redeemable_codes.client')]
        private readonly HttpClientInterface $redeemableCodesClient,
        #[Target('kurogames.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly UnifiedNotificationService $notificationService,
        private readonly GameProfileEmbedFactory $embedFactory,
    ) {
    }

    public static function getNotifiedKey(int $profileId, string $code): string
    {
        // Codes are plain letters and digits; encoding keeps any other character out of the reserved ones of PSR-6
        return \sprintf('manual_notified_%d_%s', $profileId, rawurlencode($code));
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
     * Sends the codes the profile was not told about yet, in one notification, then remembers them.
     *
     * @param list<RedeemCode> $codes
     *
     * @return int number of codes notified
     */
    public function notifyProfile(HasCodeNotificationsInterface $game, KurogamesGameProfile $profile, array $codes): int
    {
        $profileId = $profile->getId();
        $user = $profile->getAccount()?->getUser();
        if (null === $profileId || null === $user) {
            return 0;
        }

        $newCodes = array_values(array_filter($codes, fn (RedeemCode $code): bool => !$this->cache->hasItem(self::getNotifiedKey($profileId, $code->code))));

        $notified = 0;
        foreach (array_chunk($newCodes, self::MAX_CODES_PER_NOTIFICATION) as $chunk) {
            $embed = $this->embedFactory->create(
                $profile,
                'Code Redeem',
                \sprintf("%s - Manual Redemption Required\n%s", 1 === \count($chunk) ? 'Code Found' : 'Codes Found', $game->getRedeemCodeInstructions()),
            );
            foreach ($chunk as $code) {
                $embed->addField($code->code, [] !== $code->rewards ? implode("\n", $code->rewards) : 'Rewards unknown', icon: '💰');
            }

            $this->notificationService->sendToUser($user, $embed, $profile->getNotificationPlatforms());

            foreach ($chunk as $code) {
                // No expiry: the pool has no default lifetime
                $this->cache->save($this->cache->getItem(self::getNotifiedKey($profileId, $code->code))->set(true));
                ++$notified;
            }
        }

        return $notified;
    }
}
