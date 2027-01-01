<?php

namespace App\Tests\KurogamesBundle\Service\Catalog;

use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\GamesBundle\Service\PullImageWarmup;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Catalog\WwCatalogBuilder;
use App\KurogamesBundle\Service\Catalog\WwCatalogUpdater;
use App\Tests\GamesBundle\Fixtures\RecordingPullImageWarmup;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tiny fake of the two catalog sources served through MockHttpClient: the nanoka data files of a live ("3.8") and a
 * latest ("4.0.0") version, and the irminsul.gg wuwa files with three resonator phases and two weapon phases. The
 * entries follow the shape of the real files, reduced to the fields the builder reads; ids and times are made up
 * where it helps the tests.
 */
final class WwCatalogFixture
{
    public const string NANOKA = 'https://static.nanoka.cc/';
    public const string IRMINSUL = 'https://api.irminsul.gg/';

    private const string IMAGES = '/Game/Aki/UI/UIResources/Common/Image/';

    /** @var list<string> requested URLs, in order */
    public array $requestedUrls = [];

    /** @var array<string, mixed> URL => decoded JSON (or raw string); null = 404 */
    public array $files;

    /**
     * @param array<string, mixed> $files URL => decoded JSON (or raw string); null = 404
     */
    public function __construct(array $files = [])
    {
        $this->files = array_replace(self::defaultFiles(), $files);
    }

    public function client(string $baseUri): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requestedUrls[] = $url;

            $content = $this->files[$url] ?? null;
            if (null === $content) {
                return new MockResponse('<html>Not Found</html>', ['http_code' => 404]);
            }

            return new MockResponse(
                is_string($content) ? $content : json_encode($content, \JSON_THROW_ON_ERROR),
                ['response_headers' => ['content-type' => 'application/json']],
            );
        }, $baseUri);
    }

    public function builder(?LoggerInterface $logger = null): WwCatalogBuilder
    {
        return new WwCatalogBuilder(
            $this->client(self::NANOKA),
            new IrminsulClient($this->client(self::IRMINSUL)),
            new IrminsulPhaseNormalizer(new NullLogger()),
            $logger ?? new NullLogger(),
        );
    }

    public function updater(WwCatalog $catalog, PullImageWarmup $images = new RecordingPullImageWarmup()): WwCatalogUpdater
    {
        return new WwCatalogUpdater($this->builder(), $catalog, new NullLogger(), $images);
    }

    /**
     * A catalog read from the given pool, already built from the default files.
     */
    public static function builtCatalog(CacheItemPoolInterface $pool): WwCatalog
    {
        $catalog = new WwCatalog($pool);
        new self()->updater($catalog)->update();

        return $catalog;
    }

    /**
     * @return array<string, mixed>
     */
    public static function resonator(string $name, int $rank, int $head): array
    {
        return [
            'icon' => sprintf('%1$sIconRoleHead256/T_IconRoleHead256_%2$d_UI.T_IconRoleHead256_%2$d_UI', self::IMAGES, $head),
            'background' => self::IMAGES.'IconRolePile/T_IconRole_Pile_x_UI.T_IconRole_Pile_x_UI',
            'rank' => $rank,
            'en' => $name,
            'zh' => '测试',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function weapon(string $name, int $rank, string $icon): array
    {
        return ['icon' => sprintf('%1$sIconWeapon/%2$s.%2$s', self::IMAGES, $icon), 'rank' => $rank, 'type' => 1, 'en' => $name];
    }

    /**
     * Detail file of a resonator: skin id => [sort index, portrait file name].
     *
     * @param array<int, array{int, string}> $skins
     *
     * @return array<string, mixed>
     */
    public static function detail(int $id, array $skins): array
    {
        $skin = [];
        foreach ($skins as $skinId => [$sortIndex, $portrait]) {
            $skin[(string) $skinId] = ['id' => $skinId, 'sort_index' => $sortIndex, 'portrait' => sprintf('%1$sPixActivity/%2$s.%2$s', self::IMAGES, $portrait)];
        }

        return ['id' => $id, 'skin' => $skin];
    }

    /**
     * @return array<string, mixed>
     */
    public static function irminsulItem(int $id, string $name, string $displayName, int $rarity): array
    {
        return ['id' => $id, 'name' => $name, 'displayName' => $displayName, 'rarity' => $rarity];
    }

    /**
     * @param list<string> $rateUps
     *
     * @return array<string, mixed>
     */
    public static function banner(int $id, string $version, string $start, string $end, array $rateUps, ?string $title = null): array
    {
        return array_filter(['id' => $id, 'version' => $version, 'title' => $title, 'start' => $start, 'end' => $end, 'rateUps' => $rateUps], static fn (mixed $value): bool => null !== $value);
    }

    /**
     * Resonator banners of the default files, the second half listing a rate-up name ("Nobody") that is no
     * irminsul item: its rate-up list cannot be completed.
     *
     * @return array<string, mixed>
     */
    public static function filesWithAnUnresolvedRateUp(): array
    {
        return [
            self::IRMINSUL.'v2/wuwa/banner-characters.json' => [
                self::banner(10039, '3.5.0', '2026-07-10 10:00:00 UTC+8', '2026-08-19 11:59:59', ['Jinhsi'], 'Starpath Reverbs'),
                self::banner(10040, '3.5.1', '2026-07-10 10:00:00 UTC+8', '2026-07-30 09:59:59', ['Yangyang Xuanling', 'Aalto']),
                self::banner(10041, '3.5.2', '2026-07-30 10:00:00', '2026-08-19 11:59:59', ['Lynae', 'Taoqi', 'Nobody']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultFiles(): array
    {
        return [
            self::NANOKA.'manifest.json' => [
                'gi' => ['latest' => '6.2', 'live' => '6.2'],
                'ww' => ['latest' => '4.0.0', 'available' => ['3.8', '4.0.0'], 'live' => '3.8', 'new' => ['character' => [1213]]],
            ],
            self::NANOKA.'ww/3.8/character.json' => [
                '1403' => self::resonator('Aalto', 4, 12),
                '1601' => self::resonator('Taoqi', 4, 5),
                '1503' => self::resonator('Verina', 5, 21),
                '1610' => self::resonator('Yangyang: Xuanling', 5, 70),
                '1304' => self::resonator('Jinhsi', 5, 24),
                '1509' => self::resonator('Lynae', 5, 60),
                // No English name: skipped
                '1999' => ['icon' => self::IMAGES.'IconRoleHead256/T_IconRoleHead256_99_UI.T_IconRoleHead256_99_UI', 'rank' => 5, 'zh' => '无名'],
            ],
            self::NANOKA.'ww/4.0.0/character.json' => [
                // Already in the live version, which wins
                '1403' => self::resonator('Aalto (beta)', 5, 13),
                '1213' => self::resonator('Anna', 5, 78),
            ],
            self::NANOKA.'ww/3.8/weapon.json' => [
                '21010011' => self::weapon('Training Broadblade', 1, 'T_IconWeapon21010011_UI'),
                '21050116' => self::weapon('Blooming Jadehaven', 5, 'T_IconWeapon21050116_UI'),
                '21020044' => self::weapon('Variation', 4, 'T_IconWeapon21020044_UI'),
                // The icon file does not always carry the id of the weapon
                '21030045' => self::weapon('Thunderbolt', 4, 'T_IconWeapon_21030045_UI'),
            ],
            self::NANOKA.'ww/4.0.0/weapon.json' => [
                '21050116' => self::weapon('Blooming Jadehaven', 5, 'T_IconWeapon21050116_UI'),
                '21010114' => self::weapon('Old Fang', 4, 'T_IconWeapon21010114_UI'),
            ],
            self::NANOKA.'ww/3.8/en/character/1403.json' => self::detail(1403, [81001403 => [0, 'T_ActivityRoleQiushui']]),
            self::NANOKA.'ww/3.8/en/character/1601.json' => self::detail(1601, [81001601 => [0, 'T_ActivityRoleTaohua']]),
            self::NANOKA.'ww/3.8/en/character/1503.json' => self::detail(1503, [81001503 => [0, 'T_ActivityRoleWeilinai']]),
            self::NANOKA.'ww/3.8/en/character/1610.json' => self::detail(1610, [81001610 => [0, 'T_ActivityRoleXuanling']]),
            // The alternate skin is listed first but sorted after the original one
            self::NANOKA.'ww/3.8/en/character/1304.json' => self::detail(1304, [81011304 => [10, 'T_ActivityRoleJinxi2'], 81001304 => [0, 'T_ActivityRoleJinxi']]),
            self::NANOKA.'ww/3.8/en/character/1509.json' => self::detail(1509, [81001509 => [0, 'T_ActivityRoleLynae']]),
            self::NANOKA.'ww/4.0.0/en/character/1213.json' => self::detail(1213, [81001213 => [0, 'T_ActivityRoleAnna']]),

            self::IRMINSUL.'v2/wuwa/characters.json' => [
                self::irminsulItem(1403, 'Aalto', 'Aalto', 4),
                self::irminsulItem(1601, 'Taoqi', 'Taoqi', 4),
                self::irminsulItem(1503, 'Verina', 'Verina', 5),
                self::irminsulItem(1610, 'Yangyang Xuanling', 'Yangyang: Xuanling', 5),
                self::irminsulItem(1304, 'Jinhsi', 'Jinhsi', 5),
                self::irminsulItem(1509, 'Lynae', 'Lynae', 5),
            ],
            self::IRMINSUL.'v2/wuwa/weapons.json' => [
                self::irminsulItem(21050116, 'Blooming Jadehaven', 'Blooming Jadehaven', 5),
                self::irminsulItem(21020044, 'Variation', 'Variation', 4),
            ],
            self::IRMINSUL.'v2/wuwa/banner-characters.json' => [
                // Version-long entry beside the two halves
                self::banner(10039, '3.5.0', '2026-07-10 10:00:00 UTC+8', '2026-08-19 11:59:59', ['Jinhsi'], 'Starpath Reverbs'),
                self::banner(10040, '3.5.1', '2026-07-10 10:00:00 UTC+8', '2026-07-30 09:59:59', ['Yangyang Xuanling', 'Aalto']),
                self::banner(10041, '3.5.2', '2026-07-30 10:00:00', '2026-08-19 11:59:59', ['Lynae', 'Taoqi']),
            ],
            self::IRMINSUL.'v2/wuwa/banner-weapons.json' => [
                self::banner(20040, '3.5.1', '2026-07-10 10:00:00 UTC+8', '2026-07-30 09:59:59', ['Blooming Jadehaven', 'Variation']),
                self::banner(20041, '3.5.2', '2026-07-30 10:00:00', '2026-08-19 11:59:59', ['Variation']),
            ],
        ];
    }
}
