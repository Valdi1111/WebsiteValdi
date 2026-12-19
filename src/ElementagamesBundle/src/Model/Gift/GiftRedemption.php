<?php

namespace App\ElementagamesBundle\Model\Gift;

/**
 * One row of the code redemption history of a role.
 */
final readonly class GiftRedemption
{
    /**
     * Clock of the gift site's `created_at`: UTC+8 whatever the role's server (seen by the user on a Europe role,
     * 2026-12-19: the history matches the in-game mail, which is in UTC+8). A fixed offset, as UTC+8 has no daylight
     * saving time.
     */
    public const string TIMEZONE = '+08:00';

    /**
     * @param ?\DateTimeImmutable $redeemedAt when the code was redeemed, null when Elementa's time cannot be read
     */
    public function __construct(
        public string $id,
        public string $code,
        public ?\DateTimeImmutable $redeemedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromAnswer(array $row): ?self
    {
        $string = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

        $code = $string($row['code'] ?? null);
        if ($code === '') {
            return null;
        }

        return new self($string($row['id'] ?? null), $code, self::parseTime($string($row['created_at'] ?? null)));
    }

    /**
     * Reads the "YYYY-MM-DD HH:MM:SS" wall-clock time of the gift site, which carries no timezone, as UTC+8.
     */
    private static function parseTime(string $value): ?\DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone(self::TIMEZONE));
        $errors = \DateTimeImmutable::getLastErrors();

        // createFromFormat() rolls an impossible date (2026-02-30) over instead of failing: refuse it as unreadable
        if ($time === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $time;
    }
}
