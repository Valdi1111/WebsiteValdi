<?php

namespace App\KurogamesBundle\Service\Catalog;

use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulException;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\GamesBundle\Service\Irminsul\IrminsulTimeRules;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the Wuthering Waves catalog (shape documented on WwCatalog) from two public sources.
 *
 * Items, from static.nanoka.cc: manifest.json names the "live" and "latest" data versions of the game; the
 * character.json and weapon.json lists of the live version are read first, then the ones of the latest version for
 * the ids the live one does not have (upcoming resonators and weapons). Each entry gives the English name, the
 * rarity ("rank") and the game path of its icon. The splash art of a resonator is the "portrait" of its original
 * skin, only found in its detail file: one more request per resonator, to the version that lists it.
 *
 * Image paths: nanoka serves a game asset "/Game/Aki/UI/{path}.{object}" as "assets/ww/{path}.webp", so "{path}"
 * is what the catalog stores. Resonator lists carry the square 256 px head icon: the round one is the same file
 * name in the "IconRoleHeadCircle256" set. A weapon has no larger artwork than its icon, so it previews its icon.
 *
 * Banners, from irminsul.gg (wuwa): banner-characters.json and banner-weapons.json, normalized with the Wuthering
 * Waves time rules. Their "rateUps" name the 5★ and 4★ items of every banner running in the phase by the exact
 * irminsul "name" ("Yangyang Xuanling", which nanoka writes "Yangyang: Xuanling"), so they are resolved to ids with
 * irminsul's own characters.json and weapons.json, whose ids are the game ids. An unknown or ambiguous name logs a
 * warning (once per name) and is skipped.
 *
 * An unreadable manifest, item list or irminsul file, or a list without usable entries, throws before anything is
 * saved, so the previous catalog stays in place. A splash art that cannot be read does not: the resonator keeps the
 * preview of the previous catalog, if any.
 */
class WwCatalogBuilder
{
    public const string ASSET_PREFIX = '/Game/Aki/UI/';

    private const string GAME = 'ww';
    private const string IRMINSUL_GAME = 'wuwa';

    /** nanoka item list of each item type */
    private const array NANOKA_LISTS = [
        WwCatalog::TYPE_RESONATOR => 'character',
        WwCatalog::TYPE_WEAPON => 'weapon',
    ];

    /** irminsul item file and banner file of each item type */
    private const array IRMINSUL_FILES = [
        WwCatalog::TYPE_RESONATOR => ['items' => IrminsulClient::FILE_CHARACTERS, 'banners' => IrminsulClient::FILE_BANNER_CHARACTERS],
        WwCatalog::TYPE_WEAPON => ['items' => IrminsulClient::FILE_WEAPONS, 'banners' => IrminsulClient::FILE_BANNER_WEAPONS],
    ];

    private const string HEAD_ICON = 'IconRoleHead256/T_IconRoleHead256_';
    private const string ROUND_HEAD_ICON = 'IconRoleHeadCircle256/T_IconRoleHeadCircle256_';

    public function __construct(
        #[Target('kurogames.nanoka.client')]
        private readonly HttpClientInterface $nanokaClient,
        private readonly IrminsulClient $irminsulClient,
        private readonly IrminsulPhaseNormalizer $normalizer,
        #[Target('kurogames.ww')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Builds the catalog. The result is not saved: callers persist it with WwCatalog::save().
     *
     * @param array<int, array{preview?: ?string}> $previousItems Items of the stored catalog, for the splash arts that cannot be read
     *
     * @return array{built_at: string, versions: array{live: string, latest: string}, items: array<int, array{name: string, rarity: int, type: string, icon: ?string, preview: ?string}>, phases: array<string, list<array{id: int, version: string, title: ?string, start: array{at: string, offset: ?int}, end: array{at: string, offset: ?int}, up: list<int>}>>, missing_previews: int, unresolved_names: int}
     *
     * @throws \RuntimeException when a source cannot be read or has no usable entry (the previous catalog must be kept)
     */
    public function build(array $previousItems = []): array
    {
        $versions = $this->fetchVersions();

        $items = [];
        /** @var array<int, string> $resonatorVersions resonator id => data version that lists it */
        $resonatorVersions = [];
        foreach (array_unique($versions) as $version) {
            foreach (self::NANOKA_LISTS as $type => $list) {
                $path = sprintf('%s/%s/%s.json', self::GAME, $version, $list);
                $count = 0;
                foreach ($this->fetchNanoka($path) as $id => $entry) {
                    $item = is_array($entry) ? self::toItem($entry, $type) : null;
                    if (null === $item || !(is_int($id) || ctype_digit((string) $id))) {
                        continue;
                    }
                    ++$count;
                    // The live version wins: the latest one only adds what is not released yet
                    if (isset($items[(int) $id])) {
                        continue;
                    }
                    $items[(int) $id] = $item;
                    if (WwCatalog::TYPE_RESONATOR === $type) {
                        $resonatorVersions[(int) $id] = $version;
                    }
                }
                if (0 === $count) {
                    throw new \RuntimeException(sprintf('nanoka %s has no usable item.', $path));
                }
            }
        }

        $missingPreviews = 0;
        foreach ($this->fetchSplashArts($resonatorVersions) as $id => $preview) {
            if (null === $preview) {
                ++$missingPreviews;
                $previous = $previousItems[$id]['preview'] ?? null;
                $preview = is_string($previous) && '' !== $previous ? $previous : null;
            }
            $items[$id]['preview'] = $preview;
        }
        ksort($items);

        $phases = [];
        $unresolved = [];
        foreach (self::IRMINSUL_FILES as $type => ['items' => $itemFile, 'banners' => $bannerFile]) {
            /** @var array<string, list<int>> $idsByName exact irminsul name => item ids */
            $idsByName = [];
            foreach ($this->irminsulClient->fetch(self::IRMINSUL_GAME, $itemFile) as $entry) {
                $id = $entry['id'] ?? null;
                $name = is_string($entry['name'] ?? null) ? trim($entry['name']) : '';
                if ((is_int($id) || (is_string($id) && ctype_digit($id))) && '' !== $name) {
                    $idsByName[$name][] = (int) $id;
                }
            }

            $normalized = $this->normalizer->normalize($this->irminsulClient->fetch(self::IRMINSUL_GAME, $bannerFile), $type, IrminsulTimeRules::wuthering(), $this->logger);
            if ([] === $normalized) {
                throw new IrminsulException(sprintf('irminsul.gg %s/%s.json has no usable phase.', self::IRMINSUL_GAME, $bannerFile));
            }

            $phases[$type] = [];
            foreach ($normalized as $phase) {
                $up = [];
                // A rate-up name that matches no single item leaves the list of the phase incomplete: the catalog
                // then cannot tell that an item pulled in it was not featured
                $incomplete = false;
                foreach ($phase['rate_ups'] as $name) {
                    $ids = array_values(array_unique($idsByName[$name] ?? []));
                    if (1 !== count($ids)) {
                        $incomplete = true;
                        if (!isset($unresolved[$type][$name])) {
                            $unresolved[$type][$name] = true;
                            $this->logger->warning(sprintf('Wuthering Waves catalog: rate-up name skipped, %s', [] === $ids ? 'no item has it' : 'several items have it'), [
                                'name' => $name,
                                'type' => $type,
                                'version' => $phase['version'],
                            ]);
                        }
                        continue;
                    }
                    if (!isset($items[$ids[0]])) {
                        // Still a valid rate-up: the pull records carry the same id
                        $this->logger->notice('Wuthering Waves catalog: rate-up item missing from nanoka', ['id' => $ids[0], 'name' => $name, 'version' => $phase['version']]);
                    }
                    $up[] = $ids[0];
                }

                $phases[$type][] = [
                    'id' => $phase['id'],
                    'version' => $phase['version'],
                    'title' => $phase['title'],
                    'start' => $phase['start'],
                    'end' => $phase['end'],
                    'up' => array_values(array_unique($up)),
                    'incomplete' => $incomplete,
                ];
            }
        }

        $unresolvedNames = array_sum(array_map('count', $unresolved));
        $this->logger->info('Wuthering Waves catalog built', [
            'live' => $versions['live'],
            'latest' => $versions['latest'],
            'items' => count($items),
            'resonator_phases' => count($phases[WwCatalog::TYPE_RESONATOR]),
            'weapon_phases' => count($phases[WwCatalog::TYPE_WEAPON]),
            'missing_previews' => $missingPreviews,
            'unresolved_names' => $unresolvedNames,
        ]);

        return [
            'built_at' => new \DateTimeImmutable()->format(\DateTimeInterface::ATOM),
            'versions' => $versions,
            'items' => $items,
            'phases' => $phases,
            'missing_previews' => $missingPreviews,
            'unresolved_names' => $unresolvedNames,
        ];
    }

    /**
     * Path of a game asset on the nanoka asset host, without extension:
     * "/Game/Aki/UI/UIResources/Common/Image/IconWeapon/T_IconWeapon21010011_UI.T_IconWeapon21010011_UI" gives
     * "UIResources/Common/Image/IconWeapon/T_IconWeapon21010011_UI". Null for anything else.
     */
    public static function assetPath(mixed $gamePath): ?string
    {
        if (!is_string($gamePath) || !str_starts_with($gamePath, self::ASSET_PREFIX)) {
            return null;
        }

        $path = substr($gamePath, strlen(self::ASSET_PREFIX));
        $slash = strrpos($path, '/');
        $dot = strpos($path, '.', false === $slash ? 0 : $slash);
        if (false !== $dot) {
            $path = substr($path, 0, $dot);
        }

        return 1 === preg_match('#^[\w-]+(/[\w-]+)*$#', $path) ? $path : null;
    }

    /**
     * @return array{live: string, latest: string}
     */
    private function fetchVersions(): array
    {
        $game = $this->fetchNanoka('manifest.json')[self::GAME] ?? null;
        $live = is_array($game) ? self::versionOf($game['live'] ?? null) : null;
        $latest = is_array($game) ? self::versionOf($game['latest'] ?? null) : null;
        if (null === $live && null === $latest) {
            throw new \RuntimeException('nanoka manifest.json names no Wuthering Waves data version.');
        }

        return ['live' => $live ?? $latest, 'latest' => $latest ?? $live];
    }

    private static function versionOf(mixed $version): ?string
    {
        return is_string($version) && 1 === preg_match('/^[\w.-]+$/', $version) ? $version : null;
    }

    /**
     * @return array<mixed>
     *
     * @throws \RuntimeException when the file cannot be read or is not a JSON object
     */
    private function fetchNanoka(string $path): array
    {
        try {
            // toArray() throws on transport errors, on 3xx/4xx/5xx responses and on invalid JSON
            return $this->nanokaClient->request('GET', $path)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('nanoka %s could not be read: %s', $path, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Splash art path of each resonator (null when it cannot be read), from the detail files requested together.
     *
     * @param array<int, string> $resonatorVersions resonator id => data version
     *
     * @return array<int, ?string>
     */
    private function fetchSplashArts(array $resonatorVersions): array
    {
        $responses = [];
        foreach ($resonatorVersions as $id => $version) {
            $responses[$id] = $this->nanokaClient->request('GET', sprintf('%s/%s/en/character/%d.json', self::GAME, $version, $id));
        }

        $previews = [];
        foreach ($responses as $id => $response) {
            try {
                $previews[$id] = self::splashArtOf($response->toArray());
                $error = null === $previews[$id] ? 'no portrait in the detail file' : null;
            } catch (HttpClientExceptionInterface $e) {
                $previews[$id] = null;
                $error = $e->getMessage();
            }
            if (null !== $error) {
                $this->logger->warning('Wuthering Waves catalog: resonator splash art not found', ['id' => $id, 'version' => $resonatorVersions[$id], 'error' => $error]);
            }
        }

        return $previews;
    }

    /**
     * Portrait of the original skin: the one sorted first ("sort_index" 0), the lowest skin id on equal indexes.
     *
     * @param array<mixed> $detail
     */
    private static function splashArtOf(array $detail): ?string
    {
        $skins = [];
        foreach (is_array($detail['skin'] ?? null) ? $detail['skin'] : [] as $skinId => $skin) {
            $portrait = is_array($skin) ? self::assetPath($skin['portrait'] ?? null) : null;
            if (null !== $portrait) {
                $skins[] = [[is_int($skin['sort_index'] ?? null) ? $skin['sort_index'] : \PHP_INT_MAX, (int) $skinId], $portrait];
            }
        }
        usort($skins, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $skins[0][1] ?? null;
    }

    /**
     * @param array<mixed> $entry
     *
     * @return array{name: string, rarity: int, type: string, icon: ?string, preview: ?string}|null
     */
    private static function toItem(array $entry, string $type): ?array
    {
        $name = is_string($entry['en'] ?? null) ? trim($entry['en']) : '';
        $rarity = $entry['rank'] ?? null;
        if ('' === $name || !is_int($rarity) || $rarity < 1 || $rarity > 5) {
            return null;
        }

        $icon = self::assetPath($entry['icon'] ?? null);
        if (WwCatalog::TYPE_RESONATOR === $type) {
            $icon = null === $icon ? null : str_replace(self::HEAD_ICON, self::ROUND_HEAD_ICON, $icon);

            return ['name' => $name, 'rarity' => $rarity, 'type' => $type, 'icon' => $icon, 'preview' => null];
        }

        return ['name' => $name, 'rarity' => $rarity, 'type' => $type, 'icon' => $icon, 'preview' => $icon];
    }
}
