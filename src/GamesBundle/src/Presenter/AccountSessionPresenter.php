<?php

namespace App\GamesBundle\Presenter;

use App\CoreBundle\Model\Notification\UniversalEmbed;

/**
 * The notification to the owner of an account whose session was lost, or works again: the same words for every provider.
 */
final class AccountSessionPresenter
{
    /**
     * @param string $service     what refused the session (e.g. "HoYoLAB")
     * @param string $provider    owner of the account, for the footer (e.g. "HoYoverse")
     * @param string $consequence what stops until the next login, as a sentence; empty when nothing does
     */
    public static function lost(string $service, string $provider, ?int $accountId, string $consequence, \DateTimeImmutable $now): UniversalEmbed
    {
        return self::create(
            $service.' Session Expired',
            rtrim(\sprintf('%s refused the session of account #%d: log in again on the site (Re-login). %s', $service, $accountId, $consequence)),
            0xED4245,
            $provider,
            $now,
        );
    }

    public static function restored(string $service, string $provider, ?int $accountId, \DateTimeImmutable $now): UniversalEmbed
    {
        return self::create($service.' Session Restored', \sprintf('The session of %s account #%d is working again.', $service, $accountId), 0x57F287, $provider, $now);
    }

    private static function create(string $title, string $description, int $color, string $provider, \DateTimeImmutable $now): UniversalEmbed
    {
        return new UniversalEmbed()
            ->setTitle($title)
            ->setDescription($description)
            ->setColor($color)
            ->setFooterText($provider.' account')
            ->setTimestamp($now);
    }
}
