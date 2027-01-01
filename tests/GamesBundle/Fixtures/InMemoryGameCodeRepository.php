<?php

namespace App\Tests\GamesBundle\Fixtures;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Repository\GameCodeRepository;

class InMemoryGameCodeRepository extends GameCodeRepository
{
    /** @var list<GameCode> */
    public array $codes = [];

    /** How many of the next saves fail */
    public int $failures = 0;

    public function __construct()
    {
    }

    public function findActiveOr(string $game, array $codes): array
    {
        $keys = array_map(RedeemCode::key(...), $codes);
        $found = array_values(array_filter($this->ofGame($game), static fn (GameCode $code): bool => $code->isActive() || in_array(RedeemCode::key($code->getCode()), $keys, true)));
        usort($found, static fn (GameCode $a, GameCode $b): int => $b->getSeenAt() <=> $a->getSeenAt());

        return $found;
    }

    /**
     * @return list<GameCode>
     */
    public function findActive(string $game): array
    {
        return $this->findActiveOr($game, []);
    }

    public function save(array $codes): void
    {
        if ($this->failures > 0) {
            --$this->failures;

            throw new \RuntimeException('The database is not available.');
        }
        foreach ($codes as $code) {
            if (!in_array($code, $this->codes, true)) {
                $this->codes[] = $code;
            }
        }
    }

    /**
     * @return list<string> the codes that the players were told about
     */
    public function announced(): array
    {
        return array_values(array_map(static fn (GameCode $code): string => $code->getCode(), array_filter($this->codes, static fn (GameCode $code): bool => $code->isAnnounced())));
    }

    /**
     * @return list<GameCode>
     */
    private function ofGame(string $game): array
    {
        return array_values(array_filter($this->codes, static fn (GameCode $code): bool => new \ReflectionProperty(GameCode::class, 'game')->getValue($code) === $game));
    }
}
