<?php

namespace App\Tests\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\KurogamesBundle\Service\Timeline\WwEventReader;
use PHPUnit\Framework\TestCase;

class WwEventReaderTest extends TestCase
{
    /**
     * Its start is in the patch notes of its version, which are gone: the entry stored in that version stays.
     */
    public function testAnEventThatOutlastsItsVersionIsNotReadAgain(): void
    {
        $client = WwNoticeFixture::client(more: [['[Resounding Waves] Anniversary in Numbers', '<p>✦Duration✦</p><p>Version 3.8 Update - 2027-01-23 23:59 (server time)</p>']]);

        $this->assertNotContains('Resounding Waves', array_column(new WwEventReader($client, WwNoticeFixture::parser())->read(), 'name'));
    }

    public function testTheRunningEventsAndTheNextOnes(): void
    {
        $items = new WwEventReader(WwNoticeFixture::client(), WwNoticeFixture::parser())->read();

        // From the notice, or from the patch notes
        $this->assertSame([null, 'What is it like in the New Federation?', 'Train with the Mechsuit.', null], array_column($items, 'description'));
        $europe = new \DateTimeZone('+01:00');
        $this->assertSame([
            'back to solaris|2026-12-22' => ['Back to Solaris', '2026-12-22 04:00', '2027-02-01 16:59', true],
            'traces of the past|2026-12-31' => ['Traces of the Past', '2026-12-31 04:00', '2027-01-14 03:59', true],
            // From the patch notes
            'sync simulation|2027-01-14' => ['Sync Simulation', '2027-01-14 10:00', '2027-02-01 03:59', false],
            'gifts of wilderness|2026-12-22' => ['Gifts of Wilderness', '2026-12-22 04:00', '2027-02-01 03:59', false],
        ], array_column(array_map(static fn (TimelineItem $item): array => [
            $item->key,
            [$item->name, $item->start->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'), $item->end->toInstant($europe)->setTimezone($europe)->format('Y-m-d H:i'), $item->imageUrl !== null],
        ], $items), 1, 0));
    }
}
