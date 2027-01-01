<?php

namespace App\GamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Reads the events or the banners of a game from one source. TimelineUpdater runs it once a day and stores the result.
 */
#[AutoconfigureTag(self::TAG)]
interface TimelineReaderInterface
{
    public const string TAG = 'games.timeline_reader';

    /**
     * Key of the provider whose timeline_update task runs the reader, as in games.providers.
     */
    public function getProvider(): string;

    /**
     * Slug of the game (GameDescriptor).
     */
    public function getGame(): string;

    /**
     * @return list<TimelineKind> what the reader gives: the entries of another kind are not its own. A reading can miss
     *                            one of them, and its entries are then kept
     */
    public function getKinds(): array;

    /**
     * Everything the source lists. An ended item can be left out.
     *
     * @return list<TimelineItem>
     *
     * @throws \RuntimeException when the source cannot be read
     */
    public function read(): array;
}
