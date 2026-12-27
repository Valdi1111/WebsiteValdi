<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Game\GameInterface;
use App\ElementagamesBundle\Model\Game\HasPullTrackerInterface;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Pull\Card\PullCard;
use App\GamesBundle\Model\Pull\Card\PullCardBuilderInterface;
use App\GamesBundle\Model\Pull\PullExport;
use App\GamesBundle\Service\Pull\Card\PullCardSectionFactory;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Content of the shareable pulls card of an Elementa Games profile: one banner, or all the banners with pulls. The
 * items have no icon (no catalog exists for Silver Palace): the card shows their initials.
 */
class ElementagamesPullCardBuilder implements PullCardBuilderInterface
{
    /** 5★ pulls shown on the card of a single banner (with the "+N older" cell, four rows of eight) */
    public const int BANNER_LIMIT = 31;
    /** 5★ pulls shown per banner on the card of the whole profile (two rows of eight) */
    public const int PROFILE_LIMIT = 15;

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameId
     */
    public function __construct(
        #[AutowireLocator(services: 'elementagames.game.id', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameId,
        private readonly ElementagamesPullRepository $pullRepository,
        private readonly SilverPalacePullStatsCalculator $statsCalculator,
        private readonly PullCardSectionFactory $sectionFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function getProviderKey(): string
    {
        return 'elementagames';
    }

    public function supports(GameProfileInterface $profile): bool
    {
        return $profile instanceof ElementagamesGameProfile && $this->findGameService($profile) !== null;
    }

    public function getBanners(GameProfileInterface $profile): array
    {
        $gameService = $profile instanceof ElementagamesGameProfile ? $this->findGameService($profile) : null;
        if ($gameService === null) {
            return [];
        }

        // The configured banners and every pool with stored pulls (limited banners, "unknown"), as build() accepts them
        $banners = [];
        foreach ($gameService->getBannerGroups($this->pullRepository->findPoolNames($profile)) as $key => $group) {
            $banners[] = ['key' => (string) $key, 'name' => (string) $group['name']];
        }

        return $banners;
    }

    public function buildCard(GameProfileInterface $profile, ?string $bannerKey = null, bool $showAll = false, bool $showPlayer = false): PullCard
    {
        if (!$profile instanceof ElementagamesGameProfile) {
            throw new \InvalidArgumentException('Not an Elementa Games game profile.');
        }

        return $this->build($profile, $bannerKey, $showAll, $showPlayer);
    }

    /**
     * @param ?string $bannerKey  the pool id of the card, null for every banner with pulls
     * @param bool    $showAll    every 5★ pull instead of the newest ones (the card grows with the history)
     * @param bool    $showPlayer whether the nickname and the UID appear on the card
     *
     * @throws \InvalidArgumentException when the game has no pull tracker or the banner is unknown
     */
    public function build(ElementagamesGameProfile $profile, ?string $bannerKey = null, bool $showAll = false, bool $showPlayer = false): PullCard
    {
        $gameService = $this->findGameService($profile) ?? throw new \InvalidArgumentException('This game profile does not support pull tracking.');

        $bannerGroups = $gameService->getBannerGroups($this->pullRepository->findPoolNames($profile));
        if ($bannerKey !== null && !isset($bannerGroups[$bannerKey])) {
            throw new \InvalidArgumentException(sprintf('Unknown banner "%s".', $bannerKey));
        }

        $rarityConfig = $gameService->getRarityConfig();
        $sections = [];
        foreach ($bannerKey !== null ? [$bannerGroups[$bannerKey]] : $bannerGroups as $bannerGroup) {
            $computed = $this->statsCalculator->compute(
                $this->pullRepository->findBannerRows($profile, $bannerGroup['key']),
                $bannerGroup,
                $rarityConfig,
                $gameService->getBannerPullLabels($bannerGroup['key']),
            );
            if ($bannerKey === null && ($computed['summary']['total_pulls'] ?? 0) === 0) {
                continue;
            }

            $limit = $showAll ? null : ($bannerKey !== null ? self::BANNER_LIMIT : self::PROFILE_LIMIT);
            // recent_s_pulls is capped: s_pulls holds them all
            $sections[] = $this->sectionFactory->fromSummary($gameService, $computed['summary'], $limit, $computed['s_pulls']);
        }

        return new PullCard(
            gameName: $gameService->getGameName(),
            title: $bannerKey !== null ? $bannerGroups[$bannerKey]['name'] : 'All banners',
            sLabel: $rarityConfig->getS()->getLabel(),
            pullLabel: $rarityConfig->getPullLabel(),
            sections: $sections,
            generatedAt: $this->clock->now(),
            playerName: $showPlayer ? $profile->getNickname() : null,
            playerUid: $showPlayer ? $profile->getGameUid() : null,
        );
    }

    public function buildExport(GameProfileInterface $profile, ?string $bannerKey = null): PullExport
    {
        $gameService = $profile instanceof ElementagamesGameProfile ? $this->findGameService($profile) : null;
        if ($gameService === null) {
            throw new \InvalidArgumentException('This game profile does not support pull tracking.');
        }

        return new PullExport(
            $gameService->getGameName(),
            $profile->getGameUid(),
            $gameService->getRarityConfig(),
            // The timezone of the server: the exported files say none (see "Server timezones" in the bundle README)
            $profile->getRegion() !== null ? new \DateTimeZone($gameService->getTimezoneForRegion($profile->getRegion())) : null,
            $this->readBanners($profile, $gameService, $bannerKey),
        );
    }

    /**
     * @return \Generator<string, list<array<string, mixed>>, void>
     */
    private function readBanners(ElementagamesGameProfile $profile, GameInterface&HasPullTrackerInterface $gameService, ?string $bannerKey): \Generator
    {
        foreach ($gameService->getBannerGroups($this->pullRepository->findPoolNames($profile)) as $key => $bannerGroup) {
            if ($bannerKey === null || (string) $key === $bannerKey) {
                yield $bannerGroup['name'] => $this->statsCalculator->compute(
                    $this->pullRepository->findBannerRows($profile, $bannerGroup['key']),
                    $bannerGroup,
                    $gameService->getRarityConfig(),
                    $gameService->getBannerPullLabels($bannerGroup['key']),
                )['items'];
            }
        }
    }

    private function findGameService(ElementagamesGameProfile $profile): (GameInterface&HasPullTrackerInterface)|null
    {
        $gameId = (int) $profile->getGameId();
        $gameService = $this->locatorByGameId->has($gameId) ? $this->locatorByGameId->get($gameId) : null;

        return $gameService instanceof GameInterface && $gameService instanceof HasPullTrackerInterface ? $gameService : null;
    }
}
