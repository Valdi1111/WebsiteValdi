<?php

namespace App\GamesBundle\Model\Pull;

use App\GamesBundle\Model\Game\RarityConfig;

/**
 * The pulls of a game profile, as PullCsvExporter writes them.
 */
final readonly class PullExport
{
    /**
     * @param ?\DateTimeZone                                       $timezone timezone of the pull dates, null when it is not known
     * @param \Generator<string, list<array<string, mixed>>, void> $banners  banner name => its rows as the stats calculator of
     *                                                                        the provider returns them, oldest first; read one
     *                                                                        banner at a time, empty for an unknown banner
     */
    public function __construct(
        public string $gameName,
        public ?string $gameUid,
        public RarityConfig $rarityConfig,
        public ?\DateTimeZone $timezone,
        public \Generator $banners,
    ) {
    }
}
