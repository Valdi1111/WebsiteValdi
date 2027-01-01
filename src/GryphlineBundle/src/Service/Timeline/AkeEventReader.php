<?php

namespace App\GryphlineBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Repository\TimelineEntryRepository;
use App\GamesBundle\Service\Timeline\NoticeText;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\GryphlineBundle\Model\TimeRangeTable;
use App\GryphlineBundle\Service\Catalog\AkeDataClient;
use Psr\Clock\ClockInterface;

/**
 * Events of Arknights: Endfield from the tables of AkeData: ActivityTable.json has the events, TimeRangeTable.json their
 * times on each server. The events of a version are only there once it is out.
 *
 * The English texts are in a table of 15 MB, which is read only when an event is new.
 */
class AkeEventReader implements TimelineReaderInterface
{
    public const string GAME = 'ake';

    private const string IMAGE_URL = 'https://data.akedata.wiki/public/images/assets/beyond/dynamicassets/gameplay/ui/sprites/activity/%s.png';

    /** Trial of the operator of a banner: it lasts as long as the banner */
    private const int TYPE_OPERATOR_TRIAL = 9;

    /** AIC Support and Contingency Contract: their last stage is only the shop, days after the end of the event */
    private const array TYPES_WITH_SHOP = [25, 30];

    public function __construct(
        private readonly AkeDataClient $akeData,
        private readonly TimelineEntryRepository $repository,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getProvider(): string
    {
        return 'gryphline';
    }

    public function getGame(): string
    {
        return self::GAME;
    }

    public function getKinds(): array
    {
        return [TimelineKind::Event];
    }

    public function read(): array
    {
        $tables = $this->akeData->resolveVersion()['table_cfg_path'];
        $times = new TimeRangeTable($this->akeData->fetchJson($tables . '/TimeRangeTable.json'));

        $events = [];
        foreach ($this->akeData->fetchJson($tables . '/ActivityTable.json') as $id => $activity) {
            if (!is_array($activity) || !is_string($activity['timeId'] ?? null) || ($activity['type'] ?? null) === self::TYPE_OPERATOR_TRIAL) {
                continue;
            }
            foreach (array_keys(TimeRangeTable::OFFSETS) as $region) {
                ['open' => $start, 'close' => $end] = $times->find($activity['timeId'], $region);
                if (in_array($activity['type'] ?? null, self::TYPES_WITH_SHOP, true)) {
                    $end = self::findShopOpening($times, $activity['timeId'], $region) ?? $end;
                }
                // Without an end it is permanent, or for the new players
                if ($start === null || $end === null) {
                    continue;
                }
                $end = TimelineDate::fromArray($end);
                if (!$end->isPast($this->clock->now())) {
                    $events[(string) $id][$region] = ['activity' => $activity, 'start' => TimelineDate::fromArray($start), 'end' => $end];
                }
            }
        }

        $texts = $this->findTexts($tables, array_map(static fn (array $regions): array => reset($regions)['activity'], $events));

        $items = [];
        foreach ($events as $id => $regions) {
            foreach (isset($texts[$id]) ? $regions : [] as $region => ['activity' => $activity, 'start' => $start, 'end' => $end]) {
                $image = $activity['tabImg'] ?? null;
                $items[] = new TimelineItem(
                    kind: TimelineKind::Event,
                    key: (string) $id,
                    name: $texts[$id]['name'],
                    start: $start,
                    end: $end,
                    region: $region,
                    // The files of the site are in lower case, the names in the table are not always
                    imageUrl: is_string($image) && preg_match('/^\w+$/', $image) ? sprintf(self::IMAGE_URL, strtolower($image)) : null,
                    description: $texts[$id]['description'],
                );
            }
        }

        return $items;
    }

    /**
     * @return array{at: string, offset: int}|null
     */
    private static function findShopOpening(TimeRangeTable $times, string $timeId, string $region): ?array
    {
        $close = $times->find($timeId, $region)['close'];
        foreach ($times->stagesOf($timeId) as $stage) {
            $range = $times->find($stage, $region);
            if ($close !== null && $range['close'] === $close) {
                return $range['open'];
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $activities by event id
     *
     * @return array<string, array{name: string, description: ?string}> by event id
     */
    private function findTexts(string $tables, array $activities): array
    {
        $found = [];
        foreach ($this->repository->findOfGame(self::GAME, $this->getKinds()) as $entry) {
            $found[$entry->getSourceKey()] = ['name' => $entry->getName(), 'description' => $entry->getDescription()];
        }

        $new = array_diff_key($activities, $found);
        if ($new === []) {
            return $found;
        }

        $texts = $this->akeData->fetchJson($tables . '/I18nTextTable_EN.json');
        $read = static function (mixed $text) use ($texts): ?string {
            $id = $text['id'] ?? null;

            return is_scalar($id) && is_string($texts[(string) $id] ?? null) ? NoticeText::line($texts[(string) $id]) ?: null : null;
        };
        foreach ($new as $id => $activity) {
            $name = $read($activity['name'] ?? null);
            if ($name !== null) {
                $found[$id] = ['name' => $name, 'description' => $read($activity['desc'] ?? null)];
            }
        }

        return $found;
    }
}
