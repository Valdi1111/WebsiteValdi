<?php

namespace App\GamesBundle\Model\Code;

use App\GamesBundle\Model\Game\GameProfileInterface;

/**
 * The redeem codes of the profiles of one provider (tag games.redeemed_code_repository, see GamesBundle), for RedeemedCodes.
 */
interface RedeemedCodeRepositoryInterface
{
    public const string TAG = 'games.redeemed_code_repository';

    public function supports(GameProfileInterface $profile): bool;

    /**
     * @param list<string>|null $codes only these codes, whatever their case; null for every code
     *
     * @return list<RedeemedCodeInterface>
     */
    public function findOfProfile(GameProfileInterface $profile, ?array $codes = null): array;

    /**
     * A new row, not saved.
     */
    public function create(GameProfileInterface $profile, string $code): RedeemedCodeInterface;

    public function save(RedeemedCodeInterface ...$codes): void;

    public function remove(RedeemedCodeInterface $code): void;
}
