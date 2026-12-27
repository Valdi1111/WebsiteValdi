<?php

namespace App\GamesBundle\Service\Pull;

use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Pull\PullExport;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\Pull\Card\PullCardBuilderRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * The pulls of a game profile as a CSV file, with the same columns for every provider: the values of the pulls page,
 * oldest first, one banner after the other.
 */
class PullCsvExporter
{
    private const array COLUMNS = ['Date', 'Time zone', 'Banner', 'Pull', 'Item', 'Type', 'Rarity', 'Pity', 'Rate-up', 'Origin', 'Pull ID'];

    public function __construct(
        private readonly PullCardBuilderRegistry $builders,
        private readonly EncoderInterface $encoder,
        private readonly SluggerInterface $slugger,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The file as a download, sent one banner at a time.
     *
     * @param ?string $bannerKey the banner to export, null for all of them
     *
     * @throws \InvalidArgumentException when the profile has no pull tracker or the banner is unknown
     */
    public function createResponse(GameProfileInterface $profile, ?string $bannerKey = null): StreamedResponse
    {
        $export = $this->builders->find($profile)?->buildExport($profile, $bannerKey)
            ?? throw new \InvalidArgumentException('This game profile does not support pull tracking.');
        if (!$export->banners->valid()) {
            throw new \InvalidArgumentException(sprintf('Unknown banner "%s".', $bannerKey));
        }

        $title = sprintf('%s %s %s %s', $export->gameName, $export->gameUid, $bannerKey !== null ? $export->banners->key() : 'all banners', $this->clock->now()->format('Y-m-d'));
        $response = new StreamedResponse($this->encodeBanners($export), headers: [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->slugger->slug($title)->lower()->toString().'.csv'),
        ]);
        // Built for one user, from live data
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * @return \Generator<string>
     */
    private function encodeBanners(PullExport $export): \Generator
    {
        // Without the BOM, Excel does not read the file as UTF-8
        yield $this->encode([self::COLUMNS], [CsvEncoder::OUTPUT_UTF8_BOM_KEY => true]);

        foreach ($export->banners as $items) {
            if ($items !== []) {
                yield $this->encode(array_map(static fn (array $item): array => self::row($item, $export), $items));
            }
        }
    }

    /**
     * @param list<list<string|int|null>> $rows
     * @param array<string, mixed>        $context
     */
    private function encode(array $rows, array $context = []): string
    {
        // Names come from files and forms: a value that starts like a formula is not run by the spreadsheet
        return $this->encoder->encode($rows, CsvEncoder::FORMAT, $context + [CsvEncoder::NO_HEADERS_KEY => true, CsvEncoder::ESCAPE_FORMULAS_KEY => true]);
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return list<string|int|null> in the order of COLUMNS
     */
    private static function row(array $item, PullExport $export): array
    {
        // An unknown pull has no item: only its banner, its estimated date and its number mean something
        $isFiller = $item['origin'] === PullOrigin::Filler->value;
        // A gift that is not an item (Endfield dossiers) carries the type of its banner: left out, as on the pulls page
        $hasType = !$isFiller && (!isset($item['bonus_label']) || ($item['item_id'] ?? '') !== '');
        $banner = (string) $item['gacha_name'];
        // Rerun number of the Endfield banners, as the pulls page shows it
        $rerun = isset($item['pool_version']) ? sprintf(' #%d', $item['pool_version']) : '';
        // The ids of the game are all digits: those given to manual pulls, fillers and backup records are not
        $pullId = (string) ($item['pull_id'] ?? $item['seq_id'] ?? '');

        return [
            $item['pulled_at'],
            $export->timezone !== null ? 'UTC'.new \DateTimeImmutable($item['pulled_at'], $export->timezone)->format('P') : '',
            str_ends_with($banner, $rerun) ? $banner : $banner.$rerun,
            $item['pull_number'],
            $item['name'],
            $hasType ? $item['item_type_label'] ?? $item['item_type'] : '',
            $isFiller ? '' : self::rarityLabel($item['rarity'], $export->rarityConfig),
            $item['pity'],
            match ($item['is_up']) { true => 'yes', false => 'no', null => '' },
            $item['origin'],
            ctype_digit($pullId) ? $pullId : '',
        ];
    }

    private static function rarityLabel(?int $rarity, RarityConfig $config): string
    {
        foreach ([$config->getS(), $config->getA(), $config->getB()] as $tier) {
            if ($tier->getRarity() === $rarity) {
                return $tier->getLabel();
            }
        }

        return (string) $rarity;
    }
}
