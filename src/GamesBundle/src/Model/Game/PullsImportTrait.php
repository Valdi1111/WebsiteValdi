<?php

namespace App\GamesBundle\Model\Game;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Last import of the pulls and its reminder: the same columns on the game profile of every provider.
 */
trait PullsImportTrait
{
    /**
     * Written by AbstractPullOperationTracker::recordImport(). Null: no import since the column exists.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastPullsImportAt = null;

    /**
     * Whether the last import was the scheduled sync.
     */
    #[ORM\Column(nullable: true)]
    private ?bool $lastPullsImportAutomatic = null;

    #[ORM\Column(options: ['default' => '1'])]
    private bool $pullsReminder = true;

    /**
     * Days without an import before the first reminder, and between two reminders.
     */
    #[ORM\Column(options: ['default' => '30'])]
    private int $pullsReminderDays = 30;

    #[Ignore]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $pullsReminderSentAt = null;

    public function getLastPullsImportAt(): ?\DateTimeImmutable
    {
        return $this->lastPullsImportAt;
    }

    public function isLastPullsImportAutomatic(): ?bool
    {
        return $this->lastPullsImportAutomatic;
    }

    public function isPullsReminder(): bool
    {
        return $this->pullsReminder;
    }

    public function setPullsReminder(bool $pullsReminder): static
    {
        $this->pullsReminder = $pullsReminder;

        return $this;
    }

    public function getPullsReminderDays(): int
    {
        return $this->pullsReminderDays;
    }

    /**
     * From 1 to 180: the games delete the old history after about six months.
     */
    public function setPullsReminderDays(int $pullsReminderDays): static
    {
        $this->pullsReminderDays = min(180, max(1, $pullsReminderDays));

        return $this;
    }

    public function getPullsReminderSentAt(): ?\DateTimeImmutable
    {
        return $this->pullsReminderSentAt;
    }

    public function setPullsReminderSentAt(?\DateTimeImmutable $pullsReminderSentAt): static
    {
        $this->pullsReminderSentAt = $pullsReminderSentAt;

        return $this;
    }
}
