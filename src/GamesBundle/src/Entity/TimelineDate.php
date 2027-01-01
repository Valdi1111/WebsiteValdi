<?php

namespace App\GamesBundle\Entity;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Start or end of a timeline entry, as the games announce it: the local time of each server ("04:00 server time", a
 * different instant on each one), or a time with its offset from UTC, the same instant for everybody.
 */
#[ORM\Embeddable]
final readonly class TimelineDate
{
    /** No server is behind UTC by more: the last one where a local time comes */
    private const string LAST_SERVER = '-05:00';

    private const string FIRST_SERVER = '+08:00';

    /**
     * @param \DateTimeImmutable $at     the digits of the time, tagged as UTC (WallClockDateTimeImmutableType)
     * @param ?int               $offset hours from UTC, null for the local time of the server
     */
    private function __construct(
        #[ORM\Column(type: WallClockDateTimeImmutableType::NAME)]
        private \DateTimeImmutable $at,
        #[ORM\Column(type: Types::SMALLINT, nullable: true)]
        private ?int $offset,
    ) {
    }

    /**
     * @param array{at: string, offset: ?int} $time a time of IrminsulPhaseNormalizer
     */
    public static function fromArray(array $time): self
    {
        return new self(WallClockDateTimeImmutableType::fromString($time['at']), $time['offset']);
    }

    public static function fromTimestamp(int $timestamp): self
    {
        return new self(WallClockDateTimeImmutableType::fromDateTime(new \DateTimeImmutable('@' . $timestamp)), 0);
    }

    public function toInstant(\DateTimeZone $server): \DateTimeImmutable
    {
        $zone = $this->offset !== null ? new \DateTimeZone(sprintf('%+03d:00', $this->offset)) : $server;

        return new \DateTimeImmutable($this->at->format(WallClockDateTimeImmutableType::FORMAT), $zone);
    }

    public function addSeconds(int $seconds): self
    {
        return new self($this->at->modify(sprintf('%+d seconds', $seconds)), $this->offset);
    }

    /**
     * The limit, when this date is before it on some servers and after it on others. "05:59 server time" on the day of an
     * update, which is at 06:00 UTC+8 for everybody, is right only in Asia: on the other servers the game closes before.
     */
    public function cutAt(self $limit): self
    {
        $isAfter = fn (string $server): bool => $this->toInstant(new \DateTimeZone($server)) > $limit->toInstant(new \DateTimeZone($server));

        return $isAfter(self::LAST_SERVER) && !$isAfter(self::FIRST_SERVER) ? $limit : $this;
    }

    /**
     * Whether the date has passed on every server.
     */
    public function isPast(\DateTimeImmutable $now): bool
    {
        return $this->toInstant(new \DateTimeZone(self::LAST_SERVER)) < $now;
    }
}
