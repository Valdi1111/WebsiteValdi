<?php

namespace App\GamesBundle\Presenter;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Model\Game\GameProfileInterface;
use Psr\Clock\ClockInterface;

/**
 * Header shared by the game profile embeds: "<game> - <title>", the game footer, and the player, region and rank
 * fields. The presenters add their data fields after these three.
 */
class GameProfileEmbedFactory
{
    public const int COLOR = 0x3498DB;

    /**
     * Fields create() starts every embed with (player, region, rank): a view that shows the profile on its own drops
     * them.
     */
    public const int HEADER_FIELD_COUNT = 3;

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Time of the embeds: presenters compute "time left" from it, so an embed never mixes two clocks.
     */
    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function create(GameProfileInterface $profile, string $title, ?string $description = null): UniversalEmbed
    {
        return $this->createForGame($profile, $title, $description)
            ->addField('Player', sprintf('(`%s`) %s', $profile->getGameUid(), $profile->getNickname() ?? 'Player'), icon: '👤', inline: true)
            ->addField('Region', $profile->getParsedRegion() ?? 'Global', icon: '🌍', inline: true)
            ->addField('Rank', (string) ($profile->getLevel() ?? 1), icon: '🏆', inline: true);
    }

    /**
     * The embed without the player, for a message about the game that several users read.
     *
     * @param GameProfileInterface $profile any profile of the game: only the name of the game and the icon of the profile are read
     */
    public function createForGame(GameProfileInterface $profile, string $title, ?string $description = null): UniversalEmbed
    {
        return new UniversalEmbed()
            ->setTitle(sprintf('%s - %s', $profile->getGameName(), $title))
            ->setDescription($description)
            ->setColor(self::COLOR)
            ->setFooterText($profile->getGameName())
            ->setFooterIconUrl($profile->getIconUrl() ?? $profile->getProviderIconUrl())
            ->setTimestamp($this->clock->now());
    }
}
