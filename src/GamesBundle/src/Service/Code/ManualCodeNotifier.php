<?php

namespace App\GamesBundle\Service\Code;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Notification\GamesNotifier;

/**
 * Tells the players about the codes that they have to redeem by hand. The page of the codes of a profile lists them too,
 * until the player marks them as redeemed (ProfileCodeList).
 *
 * What was sent is saved after the notification, so a failed send is tried again by the next run.
 */
class ManualCodeNotifier
{
    /** Embeds hold 25 fields: 3 of the profile header, one per code */
    private const int MAX_CODES_PER_NOTIFICATION = 20;

    public function __construct(
        private readonly GamesNotifier $notificationService,
        private readonly GameProfileEmbedFactory $embedFactory,
        private readonly GameCodes $gameCodes,
        private readonly RedeemedCodes $redeemedCodes,
    ) {
    }

    /**
     * Codes redeemed in the game: the message is the same for every player, so there is one, which mentions all of them.
     *
     * Each code is announced once. A profile added later finds on its page the ones that are still active. As long as no
     * player can be reached the codes wait.
     *
     * @param iterable<GameProfileInterface> $profiles     profiles of one game, with the setting on
     * @param list<GameCode>                 $codes        active codes of the game
     * @param string                         $instructions where the player redeems a code
     *
     * @return int number of messages
     */
    public function announce(iterable $profiles, array $codes, string $instructions): int
    {
        $profiles = array_values(array_filter([...$profiles], fn (GameProfileInterface $profile): bool => $this->isReachable($profile)));
        $codes = array_values(array_filter($codes, static fn (GameCode $code): bool => !$code->isAnnounced()));
        if ($profiles === []) {
            return 0;
        }

        $users = array_map(static fn (GameProfileInterface $profile): User => $profile->getAccount()->getUser(), $profiles);
        $sent = 0;
        foreach (array_chunk($codes, self::MAX_CODES_PER_NOTIFICATION) as $chunk) {
            $embed = $this->embedFactory->createForGame($profiles[0], 'Code Redeem', self::describe($chunk, $instructions));
            foreach ($chunk as $code) {
                // As code: a tap copies it on Telegram
                self::addCode($embed, $code->toRedeemCode(), sprintf('`%s`', $code->getCode()));
            }

            $this->notificationService->sendToUsers($users, $embed);
            $this->gameCodes->markAnnounced($chunk);
            ++$sent;
        }

        return $sent;
    }

    /**
     * Codes that the site would redeem if the account of the profile let it: the message says which profile, and links
     * the page where the player redeems each code. The site still redeems them once the account works.
     *
     * A player that no notification can reach finds them on the page of the codes.
     *
     * @param list<RedeemCode> $codes
     * @param string|null      $redemptionLink null for a game without such a page
     *
     * @return int number of messages
     */
    public function notifyProfile(GameProfileInterface $profile, array $codes, string $instructions, ?string $redemptionLink = null): int
    {
        $redeemed = $this->redeemedCodes->of($profile, $codes);
        $newCodes = array_values(array_filter($codes, static fn (RedeemCode $code): bool => !isset($redeemed[RedeemCode::key($code->code)])));
        $isReachable = $this->isReachable($profile);

        $sent = 0;
        foreach (array_chunk($newCodes, self::MAX_CODES_PER_NOTIFICATION) as $chunk) {
            if ($isReachable) {
                $embed = $this->embedFactory->create($profile, 'Code Redeem', self::describe($chunk, $instructions));
                foreach ($chunk as $code) {
                    self::addCode($embed, $code, $redemptionLink === null ? sprintf('`%s`', $code->code) : sprintf('[%1$s](%2$s?code=%1$s)', $code->code, $redemptionLink));
                }

                $this->notificationService->sendToUser($profile->getAccount()->getUser(), $embed);
                ++$sent;
            }
            foreach ($chunk as $code) {
                $this->redeemedCodes->record($profile, $code, CodeOutcome::NotYet);
            }
        }

        return $sent;
    }

    private function isReachable(GameProfileInterface $profile): bool
    {
        $user = $profile->getAccount()?->getUser();

        return $user !== null && $this->notificationService->isReachable($user);
    }

    /**
     * @param non-empty-list<GameCode|RedeemCode> $codes
     */
    private static function describe(array $codes, string $instructions): string
    {
        return sprintf("%s - Manual Redemption Required\n%s", count($codes) === 1 ? 'Code Found' : 'Codes Found', $instructions);
    }

    private static function addCode(UniversalEmbed $embed, RedeemCode $code, string $label): void
    {
        $embed->addField('Code', $label . "\n" . (implode("\n", $code->rewards) ?: 'Rewards unknown'), icon: '💰');
    }
}
