<?php

namespace App\GamesBundle\Service\Code;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Repository\GameCodeRepository;
use Symfony\Component\Clock\ClockInterface;

/**
 * Keeps the codes of a game as its source lists them.
 */
class GameCodes
{
    public function __construct(
        private readonly GameCodeRepository $repository,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param string           $game  slug of the game
     * @param list<RedeemCode> $codes the active ones
     *
     * @return list<GameCode> the active ones, in the order of the source
     */
    public function update(string $game, array $codes): array
    {
        $known = [];
        foreach ($this->repository->findActiveOr($game, array_column($codes, 'code')) as $code) {
            $known[RedeemCode::key($code->getCode())] = $code;
        }

        $active = [];
        foreach ($codes as $code) {
            $key = RedeemCode::key($code->code);
            $active[$key] = $known[$key] ?? new GameCode($game, $code, $this->clock->now());
            $active[$key]->update($code);
        }
        $gone = array_values(array_diff_key($known, $active));
        foreach ($gone as $code) {
            $code->update(null);
        }

        $active = array_values($active);
        $this->repository->save([...$active, ...$gone]);

        return $active;
    }

    /**
     * @param list<GameCode> $codes
     */
    public function markAnnounced(array $codes): void
    {
        foreach ($codes as $code) {
            $code->announce($this->clock->now());
        }
        $this->repository->save($codes);
    }
}
