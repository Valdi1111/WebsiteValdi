<?php

namespace App\Tests\GamesBundle\Repository;

use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Repository\TimelineEntryRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class TimelineEntryRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testEntriesAreComparedInUtc(): void
    {
        new TimelineEntryRepository($this->recordingRegistry(TimelineEntry::class))->findEndingAfter(['gi'], new \DateTimeImmutable('2027-01-01T00:30:00+01:00'));

        $this->assertSame(['games' => ['gi'], 'date' => '2026-12-31 23:30:00'], $this->recordedParameters[0]);
        $this->assertSame([], $this->compileDql($this->recordedDql[0])['deprecations']);
    }
}
