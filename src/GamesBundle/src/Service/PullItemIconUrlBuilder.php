<?php

namespace App\GamesBundle\Service;

use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Pull\PullOrigin;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

class PullItemIconUrlBuilder
{
    public const string FILTER_NAME = 'games_pull_item_icon';
    public const string PREVIEW_FILTER_NAME = 'games_pull_item_preview';

    public function __construct(
        private readonly CacheManager $cacheManager,
        private readonly PullItemIconPathCodec $pathCodec,
        private readonly PullItemIconResolverManager $resolverManager,
    ) {
    }

    /**
     * @param class-string|object $gameService
     */
    public function buildUrl(string|object $gameService, PullItemIconQuery $query): ?string
    {
        $path = $this->buildPath($gameService, $query);

        return $this->url($path, self::FILTER_NAME);
    }

    /**
     * Adds icon_url (the round thumbnail) and preview_url (the click-to-zoom artwork) to pull-shaped rows;
     * both are null when the row has no item to look up, and for an image that is not made yet.
     *
     * @param class-string|object $gameService
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function enrichPullRows(string|object $gameService, array $rows): array
    {
        if (!$this->resolverManager->supportsGameService($gameService)) {
            return $rows;
        }

        return $this->addUrls($rows, fn (array $row): ?string => $this->buildRowPath($gameService, $row));
    }

    /**
     * enrichPullRows() for the callers that know the game, not its game service.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    public function enrichPullRowsByGameBiz(string $gameBiz, array $rows): array
    {
        return $this->addUrls($rows, fn (array $row): ?string => $this->buildRowPathByGameBiz($gameBiz, $row));
    }

    /**
     * @param array<int, array<string, mixed>>        $rows
     * @param \Closure(array<string, mixed>): ?string $buildPath
     *
     * @return array<int, array<string, mixed>>
     */
    private function addUrls(array $rows, \Closure $buildPath): array
    {
        foreach ($rows as &$row) {
            $path = $buildPath($row);
            $row['icon_url'] = $this->url($path, self::FILTER_NAME);
            $row['preview_url'] = $this->url($path, self::PREVIEW_FILTER_NAME);
        }
        unset($row);

        return $rows;
    }

    /**
     * Path of the item of a pull-shaped row in the filter sets, null when it has no image to look up.
     *
     * @param class-string|object $gameService
     * @param array<string, mixed> $row
     */
    public function buildRowPath(string|object $gameService, array $row): ?string
    {
        return self::hasItem($row) ? $this->buildPath($gameService, PullItemIconQuery::fromPullRow($row)) : null;
    }

    /**
     * buildRowPath() for the callers that know the profile, not its game service.
     *
     * @param array<string, mixed> $row
     */
    public function buildRowPathByGameBiz(string $gameBiz, array $row): ?string
    {
        return self::hasItem($row) ? $this->buildPathByGameBiz($gameBiz, PullItemIconQuery::fromPullRow($row)) : null;
    }

    public function buildPathByGameBiz(string $gameBiz, PullItemIconQuery $query): ?string
    {
        return $this->resolverManager->supportsGameBiz($gameBiz) ? $this->pathCodec->encode($gameBiz, $query) : null;
    }

    /**
     * LiipImagine makes an image that is not there when the browser asks for it, and keeps a PHP process busy with the
     * download meanwhile. So there is no URL before PullImageWarmup has made the image.
     */
    private function url(?string $path, string $filter): ?string
    {
        return $path !== null && $this->cacheManager->isStored($path, $filter) ? $this->cacheManager->getBrowserPath($path, $filter) : null;
    }

    /**
     * Filler rows are unknown pulls, and a bonus entry without an item (e.g. the Endfield Headhunting Dossier) has
     * nothing to look up by name: neither has an image.
     *
     * @param array<string, mixed> $row
     */
    private static function hasItem(array $row): bool
    {
        if (($row['origin'] ?? null) === PullOrigin::Filler->value) {
            return false;
        }

        return ($row['bonus_label'] ?? null) === null || ($row['item_id'] ?? null) !== null;
    }

    /**
     * @param class-string|object $gameService
     */
    private function buildPath(string|object $gameService, PullItemIconQuery $query): ?string
    {
        if (!$this->resolverManager->supportsGameService($gameService)) {
            return null;
        }

        $gameBiz = $this->resolverManager->getGameBizForService($gameService);
        if ($gameBiz === null) {
            return null;
        }

        return $this->pathCodec->encode($gameBiz, $query);
    }
}
