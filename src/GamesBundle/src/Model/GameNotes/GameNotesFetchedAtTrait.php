<?php

namespace App\GamesBundle\Model\GameNotes;

use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Fetch time of the notes (see GameNotes), set by the provider NotesTrait after the denormalization.
 */
trait GameNotesFetchedAtTrait
{
    #[Ignore]
    private ?\DateTimeImmutable $fetchedAt = null;

    #[Ignore]
    public function getFetchedAt(): ?\DateTimeImmutable
    {
        return $this->fetchedAt;
    }

    #[Ignore]
    public function setFetchedAt(?\DateTimeImmutable $fetchedAt): static
    {
        $this->fetchedAt = $fetchedAt;

        return $this;
    }

    /**
     * Instant $seconds after the fetch: turns a relative time of the payload into an absolute one, which stays
     * right however old the cached notes are. Null when either is unknown.
     */
    public function timeAfterFetch(int|string|null $seconds): ?\DateTimeImmutable
    {
        if ($this->fetchedAt === null || $seconds === null || !is_numeric($seconds)) {
            return null;
        }

        return $this->fetchedAt->modify(sprintf('+%d seconds', max(0, (int) $seconds)));
    }

    /**
     * First weekly reset after the fetch, for the games that do not send it: Monday at 04:00, server time. Null when
     * the fetch time is unknown.
     */
    public function weeklyResetAfterFetch(\DateTimeZone $serverTimezone): ?\DateTimeImmutable
    {
        if ($this->fetchedAt === null) {
            return null;
        }

        $reset = $this->fetchedAt->setTimezone($serverTimezone)->modify('monday this week 04:00');

        return $reset > $this->fetchedAt ? $reset : $reset->modify('+1 week');
    }
}
