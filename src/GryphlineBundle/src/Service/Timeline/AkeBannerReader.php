<?php

namespace App\GryphlineBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Irminsul\IrminsulClient;
use App\GamesBundle\Service\Irminsul\IrminsulPhaseNormalizer;
use App\GamesBundle\Service\Irminsul\IrminsulTimeRules;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\GryphlineBundle\Model\TimeRangeTable;
use App\GryphlineBundle\Service\Catalog\AkeCatalog;
use App\GryphlineBundle\Service\Catalog\AkeDataClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Banners of Arknights: Endfield from irminsul.gg, which lists the next ones too, closed at the time of the tables of
 * the game when they have it: the last banners of a version close at 17:00 UTC-5 on every server, and not at 12:00
 * server time, which irminsul.gg does not tell well.
 */
class AkeBannerReader implements TimelineReaderInterface
{
    private const string IRMINSUL_GAME = 'endfield';

    private const array FILES = [
        TimelineItem::CATEGORY_CHARACTER => IrminsulClient::FILE_BANNER_CHARACTERS,
        TimelineItem::CATEGORY_WEAPON => IrminsulClient::FILE_BANNER_WEAPONS,
    ];

    /** Time ids of the banners in the tables, before their version */
    private const array TIME_IDS = [
        TimelineItem::CATEGORY_CHARACTER => ['time_special_', 'time_joint_'],
        TimelineItem::CATEGORY_WEAPON => ['time_weaponbox_', 'time_joint_'],
    ];
    private const string RERUN_TIME_ID = 'time_rerun_';

    private const array TYPES = [
        TimelineItem::CATEGORY_CHARACTER => AkeCatalog::TYPE_CHAR,
        TimelineItem::CATEGORY_WEAPON => AkeCatalog::TYPE_WEAPON,
    ];

    private const int DAY = 86400;

    public function __construct(
        private readonly AkeDataClient $akeData,
        private readonly IrminsulClient $irminsulClient,
        private readonly IrminsulPhaseNormalizer $normalizer,
        #[Target('gryphline')]
        private readonly LoggerInterface $logger,
        private readonly AkeCatalog $catalog,
    ) {
    }

    public function getProvider(): string
    {
        return 'gryphline';
    }

    public function getGame(): string
    {
        return AkeEventReader::GAME;
    }

    public function getKinds(): array
    {
        return [TimelineKind::Banner];
    }

    public function read(): array
    {
        $times = new TimeRangeTable($this->akeData->fetchJson($this->akeData->resolveVersion()['table_cfg_path'] . '/TimeRangeTable.json'));

        $items = [];
        foreach (self::FILES as $category => $file) {
            $phases = $this->normalizer->normalize($this->irminsulClient->fetch(self::IRMINSUL_GAME, $file), $category, IrminsulTimeRules::endfield(), $this->logger);
            foreach (TimeRangeTable::OFFSETS as $region => $offset) {
                array_push($items, ...TimelineItem::fromPhases(array_map(function (array $phase) use ($times, $category, $region, $offset): array {
                    $start = self::onServer($phase['start'], $offset);

                    return [
                        'version' => $phase['version'],
                        'title' => $phase['title'],
                        // The rate-ups are the featured 6★ only
                        'featured' => array_map(fn (string $name): array => ['item_id' => $this->catalog->findByName($name, self::TYPES[$category])['id'] ?? null, 'name' => $name], $phase['rate_ups']),
                        'start' => $start,
                        'end' => self::findClosing($times, $phase, $category, $region, $start) ?? self::onServer($phase['end'], $offset),
                    ];
                }, $phases), $category, $region));
            }
        }

        return $items;
    }

    /**
     * The normalizer gives the server-local times of irminsul.gg at the offset of the American server. The digits are
     * the same on the others. A start given in UTC+8 is the same instant for everybody.
     *
     * @param array{at: string, offset: ?int} $time
     *
     * @return array{at: string, offset: ?int}
     */
    private static function onServer(array $time, int $offset): array
    {
        return $time['offset'] === TimeRangeTable::OFFSETS['US_EU'] ? ['at' => $time['at'], 'offset' => $offset] : $time;
    }

    /**
     * Closing of the banner in the tables. Their version numbers are not always the ones of irminsul.gg, so a time id
     * counts only when it opens with the banner.
     *
     * @param array{version: string, title: ?string} $phase
     * @param array{at: string, offset: ?int}        $start
     *
     * @return array{at: string, offset: int}|null
     */
    private static function findClosing(TimeRangeTable $times, array $phase, string $category, string $region, array $start): ?array
    {
        $prefixes = self::TIME_IDS[$category];
        if ($phase['title'] !== null && stripos($phase['title'], 'RE-Factor') !== false) {
            array_unshift($prefixes, self::RERUN_TIME_ID);
        }

        foreach ($prefixes as $prefix) {
            ['open' => $open, 'close' => $close] = $times->find($prefix . str_replace('.', '_', $phase['version']), $region);
            if ($open !== null && $close !== null && abs(IrminsulPhaseNormalizer::toInstant($open)->getTimestamp() - IrminsulPhaseNormalizer::toInstant($start)->getTimestamp()) < self::DAY) {
                return $close;
            }
        }

        return null;
    }
}
