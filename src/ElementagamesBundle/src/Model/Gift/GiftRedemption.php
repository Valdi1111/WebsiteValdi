<?php

namespace App\ElementagamesBundle\Model\Gift;

/**
 * One row of the code redemption history of a role.
 */
final readonly class GiftRedemption
{
    /**
     * @param string $redeemedAt server wall-clock time "YYYY-MM-DD HH:MM:SS" as Elementa returns it (no timezone)
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $redeemedAt,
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

        return new self($string($row['id'] ?? null), $code, $string($row['created_at'] ?? null));
    }
}
