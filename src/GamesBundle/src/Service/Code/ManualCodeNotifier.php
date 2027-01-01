<?php

namespace App\GamesBundle\Service\Code;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Notification\GamesNotifier;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Tells the players about the codes that they have to redeem by hand, each code once per profile.
 *
 * - The codes a profile has not seen go in one notification. So a profile added later, or one that turns the setting
 *   on, gets a single message with the codes active at that time: nothing is silently marked as seen, because a
 *   long-lived code is still worth redeeming.
 * - A profile that no notification can reach is skipped, and gets its codes at the first run that can reach the player.
 * - A code is remembered after its notification is sent, so a failed send is tried again by the next run.
 *
 * The memory is a pool of the provider, without expiry: the profile ids are unique only within a provider.
 */
class ManualCodeNotifier
{
    /** Embeds hold 25 fields: 3 of the profile header, one per code */
    private const int MAX_CODES_PER_NOTIFICATION = 20;

    public function __construct(
        private readonly GamesNotifier $notificationService,
        private readonly GameProfileEmbedFactory $embedFactory,
    ) {
    }

    public static function getNotifiedKey(int $profileId, string $code): string
    {
        // Codes are plain letters and digits; encoding keeps any other character out of the reserved ones of PSR-6
        return sprintf('manual_notified_%d_%s', $profileId, rawurlencode($code));
    }

    /**
     * Codes redeemed in the game: the message is the same for every player, so the profiles that miss the same codes
     * share one, which mentions all their users.
     *
     * @param iterable<GameProfileInterface> $profiles     profiles of one game, with the setting on
     * @param list<RedeemCode>               $codes        active codes of the game
     * @param string                         $instructions where the player redeems a code
     *
     * @return int number of messages
     */
    public function notifyProfiles(CacheItemPoolInterface $cache, iterable $profiles, array $codes, string $instructions): int
    {
        /** @var array<string, array{codes: list<RedeemCode>, profiles: list<GameProfileInterface>}> $groups */
        $groups = [];
        foreach ($profiles as $profile) {
            $newCodes = $this->findNewCodes($cache, $profile, $codes);
            if ($newCodes === []) {
                continue;
            }
            $key = implode("\n", array_column($newCodes, 'code'));
            $groups[$key]['codes'] = $newCodes;
            $groups[$key]['profiles'][] = $profile;
        }

        $sent = 0;
        foreach ($groups as $group) {
            $users = array_map(static fn (GameProfileInterface $profile): User => $profile->getAccount()->getUser(), $group['profiles']);
            // The icon of a profile can be the avatar of its player (Neverness to Everness): not for the others to see
            $sharesIcon = count(array_unique(array_map(static fn (GameProfileInterface $profile): ?string => $profile->getIconUrl(), $group['profiles']))) === 1;
            foreach (array_chunk($group['codes'], self::MAX_CODES_PER_NOTIFICATION) as $chunk) {
                $embed = $this->embedFactory->createForGame($group['profiles'][0], 'Code Redeem', self::describe($chunk, $instructions));
                if (!$sharesIcon) {
                    $embed->setFooterIconUrl($group['profiles'][0]->getProviderIconUrl());
                }
                foreach ($chunk as $code) {
                    // As code: a tap copies it on Telegram
                    self::addCode($embed, $code, sprintf('`%s`', $code->code));
                }

                $this->notificationService->sendToUsers($users, $embed);
                self::remember($cache, $group['profiles'], $chunk);
                ++$sent;
            }
        }

        return $sent;
    }

    /**
     * Codes that the site would redeem if the account of the profile let it: the message says which profile, and links
     * the page where the player redeems each code.
     *
     * @param list<RedeemCode> $codes
     * @param string|null      $redemptionLink null for a game without such a page
     *
     * @return int number of messages
     */
    public function notifyProfile(CacheItemPoolInterface $cache, GameProfileInterface $profile, array $codes, string $instructions, ?string $redemptionLink = null): int
    {
        $sent = 0;
        foreach (array_chunk($this->findNewCodes($cache, $profile, $codes), self::MAX_CODES_PER_NOTIFICATION) as $chunk) {
            $embed = $this->embedFactory->create($profile, 'Code Redeem', self::describe($chunk, $instructions));
            foreach ($chunk as $code) {
                self::addCode($embed, $code, $redemptionLink === null ? sprintf('`%s`', $code->code) : sprintf('[%1$s](%2$s?code=%1$s)', $code->code, $redemptionLink));
            }

            $this->notificationService->sendToUser($profile->getAccount()->getUser(), $embed);
            self::remember($cache, [$profile], $chunk);
            ++$sent;
        }

        return $sent;
    }

    /**
     * @param list<RedeemCode> $codes
     *
     * @return list<RedeemCode> empty also for a profile that no notification can reach
     */
    private function findNewCodes(CacheItemPoolInterface $cache, GameProfileInterface $profile, array $codes): array
    {
        $profileId = $profile->getId();
        $user = $profile->getAccount()?->getUser();
        if ($profileId === null || $user === null || !$this->notificationService->isReachable($user)) {
            return [];
        }

        return array_values(array_filter($codes, static fn (RedeemCode $code): bool => !$cache->hasItem(self::getNotifiedKey($profileId, $code->code))));
    }

    /**
     * @param list<RedeemCode> $codes
     */
    private static function describe(array $codes, string $instructions): string
    {
        return sprintf("%s - Manual Redemption Required\n%s", count($codes) === 1 ? 'Code Found' : 'Codes Found', $instructions);
    }

    private static function addCode(UniversalEmbed $embed, RedeemCode $code, string $label): void
    {
        $embed->addField('Code', $label . "\n" . (implode("\n", $code->rewards) ?: 'Rewards unknown'), icon: '💰');
    }

    /**
     * @param list<GameProfileInterface> $profiles
     * @param list<RedeemCode>           $codes
     */
    private static function remember(CacheItemPoolInterface $cache, array $profiles, array $codes): void
    {
        foreach ($profiles as $profile) {
            foreach ($codes as $code) {
                $cache->save($cache->getItem(self::getNotifiedKey((int) $profile->getId(), $code->code))->set(true));
            }
        }
    }
}
