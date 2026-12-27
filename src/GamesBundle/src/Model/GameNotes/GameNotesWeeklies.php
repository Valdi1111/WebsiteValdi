<?php

namespace App\GamesBundle\Model\GameNotes;

use Doctrine\Common\Collections\ArrayCollection;

/**
 * @extends ArrayCollection<int, GameNotesMetricInterface>
 */
class GameNotesWeeklies extends ArrayCollection
{
    private ?\DateTimeImmutable $resetsAt = null;

    /**
     * When the weekly activities start again and what is left of them is lost. Null when unknown.
     */
    public function getResetsAt(): ?\DateTimeImmutable
    {
        return $this->resetsAt;
    }

    public function setResetsAt(?\DateTimeImmutable $resetsAt): self
    {
        $this->resetsAt = $resetsAt;
        return $this;
    }

    public function addWeekly(GameNotesMetricInterface $metric): self
    {
        $this->add($metric);
        return $this;
    }

    public function allDone(): bool
    {
        if ($this->isEmpty()) {
            return true;
        }

        return $this->forAll(static fn ($_, GameNotesMetricInterface $metric) => $metric->isDone());
    }
}
