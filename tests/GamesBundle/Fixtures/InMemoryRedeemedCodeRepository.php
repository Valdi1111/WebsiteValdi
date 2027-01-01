<?php

namespace App\Tests\GamesBundle\Fixtures;

use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeRepositoryInterface;
use App\GamesBundle\Model\Code\RedeemedCodeTrait;
use App\GamesBundle\Model\Game\GameProfileInterface;

/**
 * The codes of the profiles of every provider, by profile id.
 */
class InMemoryRedeemedCodeRepository implements RedeemedCodeRepositoryInterface
{
    /** @var array<int, list<RedeemedCodeInterface>> */
    public array $codes = [];

    public function supports(GameProfileInterface $profile): bool
    {
        return true;
    }

    public function findOfProfile(GameProfileInterface $profile, ?array $codes = null): array
    {
        return array_values(array_filter(
            $this->codes[(int) $profile->getId()] ?? [],
            static fn (RedeemedCodeInterface $code): bool => $codes === null || in_array(RedeemCode::key($code->getCode()), array_map(RedeemCode::key(...), $codes), true),
        ));
    }

    public function create(GameProfileInterface $profile, string $code): RedeemedCodeInterface
    {
        return new class((int) $profile->getId(), $code) implements RedeemedCodeInterface {
            use RedeemedCodeTrait;

            public function __construct(public readonly int $profileId, string $code)
            {
                $this->code = $code;
            }
        };
    }

    public function save(RedeemedCodeInterface ...$codes): void
    {
        foreach ($codes as $code) {
            if (!in_array($code, $this->codes[$code->profileId] ?? [], true)) {
                $this->codes[$code->profileId][] = $code;
            }
        }
    }

    public function remove(RedeemedCodeInterface $code): void
    {
        $this->codes[$code->profileId] = array_values(array_filter($this->codes[$code->profileId], static fn (RedeemedCodeInterface $saved): bool => $saved !== $code));
    }

    /**
     * @return array<string, string|null> outcome by code
     */
    public function outcomes(int $profileId): array
    {
        $outcomes = [];
        foreach ($this->codes[$profileId] ?? [] as $code) {
            $outcomes[$code->getCode()] = $code->getOutcome()?->value;
        }

        return $outcomes;
    }
}
