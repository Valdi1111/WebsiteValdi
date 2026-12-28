<?php

namespace App\Tests\MangaBundle\Entity;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;

/**
 * What an admin corrected on a part, and what goes with the match of a series on MangaBaka.
 */
class LockedFieldsTest extends TestCase
{
    public function testTheLockedFieldsOfAPart(): void
    {
        $part = new Part(new Series(MangaFixture::library(), 'A'), 'Chapter 1.zip', PartType::Archive);
        $this->assertSame([[], false], [$part->getLockedFields(), $part->isLocked('kind')]);

        $part->setLockedFields(['kind', 'cover', 'kind']);
        $this->assertSame(['kind', 'cover'], $part->getLockedFields());
        $this->assertSame([true, false], [$part->isLocked('kind'), $part->isLocked('number')]);

        $this->assertSame([], $part->setLockedFields([])->getLockedFields());
    }

    public function testAnotherMatchDropsTheReleasesOfTheOldOne(): void
    {
        $series = new Series(MangaFixture::library(), 'A');
        $series->setReleases(5, [['number' => 1.0, 'date' => '2026-01-01']], $checked = new \DateTimeImmutable());

        $series->setMangabakaId(5);
        $this->assertSame([1, $checked], [count($series->getReleases()), $series->getReleasesChecked()]);

        $series->setMangabakaId(6);
        $this->assertSame([6, null, null], [$series->getMangabakaId(), $series->getReleases(), $series->getReleasesChecked()]);
        $this->assertNull($series->setMangabakaId(null)->getMangabakaId());
    }
}
