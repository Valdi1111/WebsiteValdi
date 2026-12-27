<?php

namespace App\KurogamesBundle\Service\Pull;

use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Pull\Card\PullCard;
use App\GamesBundle\Model\Pull\Card\PullCardBuilderInterface;
use App\GamesBundle\Model\Pull\PullExport;
use App\GamesBundle\Service\Pull\Card\PullCardSectionFactory;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\WutheringWavesService;
use Psr\Clock\ClockInterface;

/**
 * Content of the shareable pulls card of a Kuro Games game profile: one convene banner, or all the banners with pulls.
 */
class KurogamesPullCardBuilder implements PullCardBuilderInterface
{
    /** S pulls shown on the card of a single banner (with the "+N older" cell, four rows of eight) */
    public const int BANNER_LIMIT = 31;
    /** S pulls shown per banner on the card of the whole profile (two rows of eight) */
    public const int PROFILE_LIMIT = 15;

    public function __construct(
        private readonly WutheringWavesService $gameService,
        private readonly KurogamesPullRepository $pullRepository,
        private readonly KurogamesPullStatsCalculator $statsCalculator,
        private readonly PullCardSectionFactory $sectionFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function getProviderKey(): string
    {
        return 'kurogames';
    }

    public function supports(GameProfileInterface $profile): bool
    {
        return $profile instanceof KurogamesGameProfile && WutheringWavesService::GAME_BIZ === $profile->getGameBiz();
    }

    public function getBanners(GameProfileInterface $profile): array
    {
        if (!$this->supports($profile)) {
            return [];
        }

        $banners = [];
        foreach (WwConveneBanners::getNamesByKey() as $key => $name) {
            $banners[] = ['key' => (string) $key, 'name' => $name];
        }

        return $banners;
    }

    public function buildCard(GameProfileInterface $profile, ?string $bannerKey = null, bool $showAll = false, bool $showPlayer = false): PullCard
    {
        if (!$profile instanceof KurogamesGameProfile) {
            throw new \InvalidArgumentException('Not a Kuro Games game profile.');
        }

        return $this->build($profile, $bannerKey, $showAll, $showPlayer);
    }

    /**
     * @param ?string $bannerKey  the banner of the card (card pool type), null for every banner with pulls
     * @param bool    $showAll    every S pull instead of the newest ones (the card grows with the history)
     * @param bool    $showPlayer whether the nickname and the UID appear on the card
     *
     * @throws \InvalidArgumentException when the game has no pull tracker or the banner is unknown
     */
    public function build(KurogamesGameProfile $profile, ?string $bannerKey = null, bool $showAll = false, bool $showPlayer = false): PullCard
    {
        if (!$this->supports($profile)) {
            throw new \InvalidArgumentException('This game profile does not support pull tracking.');
        }

        $bannerGroups = WwConveneBanners::getBannerGroups();
        if (null !== $bannerKey && !isset($bannerGroups[$bannerKey])) {
            throw new \InvalidArgumentException(\sprintf('Unknown banner "%s".', $bannerKey));
        }

        $timezone = WwConveneBanners::findServerTimezone($this->gameService, $profile);
        $sections = [];
        foreach (null !== $bannerKey ? [$bannerKey => $bannerGroups[$bannerKey]] : $bannerGroups as $key => $bannerGroup) {
            $computed = $this->statsCalculator->compute($this->pullRepository->findBannerRows($profile, (int) $key), $bannerGroup, $timezone);
            if (null === $bannerKey && 0 === ($computed['summary']['total_pulls'] ?? 0)) {
                continue;
            }

            $limit = $showAll ? null : (null !== $bannerKey ? self::BANNER_LIMIT : self::PROFILE_LIMIT);
            $sections[] = $this->sectionFactory->fromSummary($this->gameService, $computed['summary'], $limit, $computed['s_pulls']);
        }

        $rarityConfig = WwConveneBanners::getRarityConfig();

        return new PullCard(
            gameName: $this->gameService->getGameName(),
            title: null !== $bannerKey ? $bannerGroups[$bannerKey]['name'] : 'All banners',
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
        if (!$profile instanceof KurogamesGameProfile || !$this->supports($profile)) {
            throw new \InvalidArgumentException('This game profile does not support pull tracking.');
        }

        return new PullExport(
            $this->gameService->getGameName(),
            $profile->getGameUid(),
            WwConveneBanners::getRarityConfig(),
            WwConveneBanners::findServerTimezone($this->gameService, $profile),
            $this->readBanners($profile, $bannerKey),
        );
    }

    /**
     * @return \Generator<string, list<array<string, mixed>>, void>
     */
    private function readBanners(KurogamesGameProfile $profile, ?string $bannerKey): \Generator
    {
        $timezone = WwConveneBanners::findServerTimezone($this->gameService, $profile);
        foreach (WwConveneBanners::getBannerGroups() as $key => $bannerGroup) {
            if (null === $bannerKey || (string) $key === $bannerKey) {
                yield $bannerGroup['name'] => $this->statsCalculator->compute($this->pullRepository->findBannerRows($profile, (int) $key), $bannerGroup, $timezone)['items'];
            }
        }
    }
}
