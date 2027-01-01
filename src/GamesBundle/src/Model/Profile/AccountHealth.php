<?php

namespace App\GamesBundle\Model\Profile;

/**
 * State of the login of a game account as stored on the site (no API call): a failed cookie or token refresh, an
 * expired token... The problem is a short sentence for the user, without technical details. A login that still works
 * but ends soon is ok, with a warning.
 */
final readonly class AccountHealth
{
    /** As EXPIRY_WARNING_DAYS of the Perfect World account tags (AccountStatusTags.jsx) */
    private const int EXPIRY_WARNING_DAYS = 5;

    private function __construct(
        public bool $ok,
        public ?string $problem = null,
        public ?string $warning = null,
    ) {
    }

    public static function ok(): self
    {
        return new self(true);
    }

    public static function problem(string $problem): self
    {
        return new self(false, $problem);
    }

    /**
     * A login that works until $expiresAt, which is not past: ok, with a warning in its last days.
     *
     * @param string $login subject of the warning ("The Perfect World session")
     */
    public static function validUntil(string $login, \DateTimeInterface $expiresAt, \DateTimeInterface $now): self
    {
        $daysLeft = intdiv($expiresAt->getTimestamp() - $now->getTimestamp(), 86400);
        if ($daysLeft >= self::EXPIRY_WARNING_DAYS) {
            return self::ok();
        }

        return new self(true, warning: sprintf('%s expires in %s: log in again on the site.', $login, match ($daysLeft) {
            0 => 'less than a day',
            1 => '1 day',
            default => $daysLeft . ' days',
        }));
    }
}
