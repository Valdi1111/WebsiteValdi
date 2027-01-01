<?php

namespace App\GamesBundle\Model\Code;

/**
 * A redeem code of one game profile: what the site did with it, and whether the player marked it as redeemed. One entity
 * per provider (RedeemedCodeTrait), with a foreign key to its profiles.
 */
interface RedeemedCodeInterface
{
    public function getCode(): string;

    /**
     * Null when the site never sent the code: the player marked it as redeemed.
     */
    public function getOutcome(): ?CodeOutcome;

    /**
     * Code of the answer of the publisher, null without one.
     */
    public function getAnswerCode(): ?int;

    /**
     * @return list<string>
     */
    public function getRewards(): array;

    public function getProcessedAt(): ?\DateTimeImmutable;

    public function getConfirmedAt(): ?\DateTimeImmutable;

    /**
     * @param ?int         $answerCode kept as it was when null
     * @param list<string> $rewards    kept as they were when empty
     */
    public function record(CodeOutcome $outcome, ?int $answerCode, array $rewards, \DateTimeImmutable $at): void;

    /**
     * @param list<string> $rewards kept as they were when empty
     */
    public function confirm(array $rewards, \DateTimeImmutable $at): void;

    public function undoConfirmation(): void;

    /**
     * Whether the site has nothing left to do with the code.
     */
    public function isClosed(): bool;

    /**
     * Whether the player still has to redeem it.
     */
    public function isLeftToPlayer(): bool;
}
