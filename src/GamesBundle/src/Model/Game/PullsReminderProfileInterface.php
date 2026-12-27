<?php

namespace App\GamesBundle\Model\Game;

/**
 * A stored game profile whose player is reminded to import the pulls (PullsReminderNotifier).
 */
interface PullsReminderProfileInterface extends GameProfileInterface
{
    public function getPullsReminderSentAt(): ?\DateTimeImmutable;

    public function setPullsReminderSentAt(?\DateTimeImmutable $pullsReminderSentAt): static;
}
