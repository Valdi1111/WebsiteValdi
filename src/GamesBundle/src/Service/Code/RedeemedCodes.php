<?php

namespace App\GamesBundle\Service\Code;

use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeRepositoryInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * What the site remembers of the redeem codes of a profile, in the table of its provider.
 */
class RedeemedCodes
{
    /**
     * @param iterable<RedeemedCodeRepositoryInterface> $repositories
     */
    public function __construct(
        #[AutowireIterator(RedeemedCodeRepositoryInterface::TAG)]
        private readonly iterable $repositories,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<RedeemCode>|null $codes only these codes, null for every code
     *
     * @return array<string, RedeemedCodeInterface> by RedeemCode::key()
     */
    public function of(GameProfileInterface $profile, ?array $codes = null): array
    {
        $redeemed = [];
        foreach ($this->repositoryOf($profile)->findOfProfile($profile, $codes !== null ? array_column($codes, 'code') : null) as $code) {
            $redeemed[RedeemCode::key($code->getCode())] = $code;
        }

        return $redeemed;
    }

    /**
     * @param list<RedeemCode> $codes
     *
     * @return list<RedeemCode> the ones that the site still has to redeem
     */
    public function findOpen(GameProfileInterface $profile, array $codes): array
    {
        $redeemed = $this->of($profile, $codes);

        return array_values(array_filter($codes, static fn (RedeemCode $code): bool => ($redeemed[RedeemCode::key($code->code)] ?? null)?->isClosed() !== true));
    }

    public function record(GameProfileInterface $profile, RedeemCode $code, CodeOutcome $outcome, ?int $answerCode = null): void
    {
        $repository = $this->repositoryOf($profile);
        $redeemed = $repository->findOfProfile($profile, [$code->code])[0] ?? $repository->create($profile, $code->code);
        $redeemed->record($outcome, $answerCode, $code->rewards, $this->clock->now());
        $repository->save($redeemed);
    }

    /**
     * The player says that the code was redeemed.
     */
    public function confirm(GameProfileInterface $profile, RedeemCode $code): void
    {
        $repository = $this->repositoryOf($profile);
        $redeemed = $repository->findOfProfile($profile, [$code->code])[0] ?? $repository->create($profile, $code->code);
        $redeemed->confirm($code->rewards, $this->clock->now());
        $repository->save($redeemed);
    }

    public function undoConfirmation(GameProfileInterface $profile, string $code): void
    {
        $repository = $this->repositoryOf($profile);
        $redeemed = $repository->findOfProfile($profile, [$code])[0] ?? null;
        if ($redeemed === null) {
            return;
        }

        $redeemed->undoConfirmation();
        $redeemed->getOutcome() === null ? $repository->remove($redeemed) : $repository->save($redeemed);
    }

    private function repositoryOf(GameProfileInterface $profile): RedeemedCodeRepositoryInterface
    {
        foreach ($this->repositories as $repository) {
            if ($repository->supports($profile)) {
                return $repository;
            }
        }

        throw new \InvalidArgumentException(sprintf('The codes of "%s" are not stored.', $profile::class));
    }
}
