<?php

namespace App\GamesBundle\Model\Code;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The columns of a RedeemedCodeInterface. The entity adds its game profile.
 */
trait RedeemedCodeTrait
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $code;

    #[ORM\Column(length: 16, nullable: true)]
    private ?CodeOutcome $outcome = null;

    #[ORM\Column(nullable: true)]
    private ?int $answerCode = null;

    /** @var list<string> */
    #[ORM\Column]
    private array $rewards = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getOutcome(): ?CodeOutcome
    {
        return $this->outcome;
    }

    public function getAnswerCode(): ?int
    {
        return $this->answerCode;
    }

    public function getRewards(): array
    {
        return $this->rewards;
    }

    public function getProcessedAt(): ?\DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function record(CodeOutcome $outcome, ?int $answerCode, array $rewards, \DateTimeImmutable $at): void
    {
        // The publisher also answers "already used" to a second attempt of the site
        if ($this->outcome === CodeOutcome::Redeemed && $outcome === CodeOutcome::AlreadyUsed) {
            return;
        }

        $this->outcome = $outcome;
        $this->answerCode = $answerCode ?? $this->answerCode;
        $this->rewards = $rewards ?: $this->rewards;
        $this->processedAt = $at;
    }

    public function confirm(array $rewards, \DateTimeImmutable $at): void
    {
        $this->rewards = $rewards ?: $this->rewards;
        $this->confirmedAt = $at;
    }

    public function undoConfirmation(): void
    {
        $this->confirmedAt = null;
    }

    public function isClosed(): bool
    {
        return $this->confirmedAt !== null || ($this->outcome !== null && $this->outcome !== CodeOutcome::NotYet);
    }

    public function isLeftToPlayer(): bool
    {
        return $this->confirmedAt === null && $this->outcome?->isLeftToPlayer() === true;
    }
}
