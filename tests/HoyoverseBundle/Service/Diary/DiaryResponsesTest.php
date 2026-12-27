<?php

namespace App\Tests\HoyoverseBundle\Service\Diary;

use App\HoyoverseBundle\Entity\HoyoverseDiaryEntry;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\RetrieveDiaryDataException;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasDiaryInterface;
use App\HoyoverseBundle\Model\ParsedCookie;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\HoyoverseBundle\Service\HoyolabUtilsService;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;

/**
 * The answers of the diary endpoints, read with the application serializer. The fields of `month_info` were checked with
 * a real account on 2026-12-26.
 */
class DiaryResponsesTest extends KernelTestCase
{
    /** @var list<array{path: string, query: array<string, string>}> */
    private array $requests = [];

    /**
     * @param class-string<GameInterface&HasDiaryInterface> $class
     * @param array<string, mixed>|null                     $data
     */
    private function createService(string $class, ?array $data): GameInterface&HasDiaryInterface
    {
        self::bootKernel();

        $service = new $class(new NullLogger());
        $service->setDenormalizer(static::getContainer()->get('serializer'));
        $service->setObjectMapper(static::getContainer()->get(ObjectMapperInterface::class));
        $service->setHoyolabUtils(new HoyolabUtilsService());
        $service->setHoyolabClient(new MockHttpClient(function (string $method, string $url) use ($data): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->requests[] = ['path' => (string) parse_url($url, PHP_URL_PATH), 'query' => $query];

            return new MockResponse(json_encode(['retcode' => 0, 'message' => 'OK', 'data' => $data], JSON_THROW_ON_ERROR));
        }));

        return $service;
    }

    private static function account(): RuntimeAccountData
    {
        return (new RuntimeAccountData())
            ->setParsedCookie(new ParsedCookie())
            ->setGameProfile((new HoyoverseGameProfile())->setGameUid('700000001')->setRegion('os_euro'));
    }

    /**
     * @return iterable<string, array{class-string, GameDiaryCurrency, array<string, mixed>, array{string, int, string, string}}>
     */
    public static function entries(): iterable
    {
        yield 'Genshin Impact' => [
            GenshinImpactService::class,
            GameDiaryCurrency::PRIMOGEM,
            ['action_id' => 1008, 'action' => 'Event Rewards', 'time' => '2026-11-30 21:15:00', 'num' => 60],
            ['2026-11-30 21:15:00', 60, '1008', 'Event Rewards'],
        ];
        yield 'Honkai: Star Rail' => [
            HonkaiStarRailService::class,
            GameDiaryCurrency::STAR_RAIL_PASS,
            ['action' => 'shop', 'action_name' => 'Store Purchase', 'time' => '2026-11-30 21:15:00', 'num' => 5],
            ['2026-11-30 21:15:00', 5, 'shop', 'Store Purchase'],
        ];
        yield 'Zenless Zone Zero' => [
            ZenlessZoneZeroService::class,
            GameDiaryCurrency::POLYCHROME,
            ['id' => '1', 'action' => 'daily_activity_rewards', 'time' => '1796073300', 'num' => 20],
            ['2026-11-30 21:15:00', 20, 'daily_activity_rewards', 'Daily Activity Rewards'],
        ];
    }

    /**
     * @param array<string, mixed>                $item
     * @param array{string, int, string, string}  $expected
     */
    #[DataProvider('entries')]
    public function testEntriesOfAPage(string $class, GameDiaryCurrency $currency, array $item, array $expected): void
    {
        $entries = $this->createService($class, ['list' => [$item]])->getDiaryEntries(self::account(), $currency, '202611', '2026-11', 2, 100);

        self::assertCount(1, $entries);
        self::assertInstanceOf(HoyoverseDiaryEntry::class, $entries[0]);
        self::assertSame($expected, [
            $entries[0]->getRecordedAt()?->format('Y-m-d H:i:s'),
            $entries[0]->getAmount(),
            $entries[0]->getActionKey(),
            $entries[0]->getActionName(),
        ]);
        self::assertSame([$currency, '2026-11', false], [$entries[0]->getCurrency(), $entries[0]->getPeriod(), $entries[0]->isStaged()]);
        self::assertStringEndsWith('/month_detail', $this->requests[0]['path']);
        self::assertSame(
            ['uid' => '700000001', 'region' => 'os_euro', 'month' => '202611', 'type' => (string) $currency->getApiType(), 'current_page' => '2', 'page_size' => '100'],
            $this->requests[0]['query'],
        );
    }

    public function testAnAnswerWithoutTheListIsNotTheEndOfTheMonth(): void
    {
        self::assertSame([], $this->createService(GenshinImpactService::class, ['list' => null])->getDiaryEntries(self::account(), GameDiaryCurrency::MORA, '11', '2026-11'));

        foreach ([null, ['uid' => '700000001']] as $data) {
            try {
                $this->createService(GenshinImpactService::class, $data)->getDiaryEntries(self::account(), GameDiaryCurrency::MORA, '11', '2026-11');
                self::fail('The page should have failed');
            } catch (RetrieveDiaryDataException $e) {
                self::assertSame('HoYoLAB answered without the list of the diary entries.', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{class-string, array<string, mixed>, array<int, int>}>
     */
    public static function totals(): iterable
    {
        yield 'Genshin Impact' => [
            GenshinImpactService::class,
            ['current_primogems' => 8671, 'current_mora' => 7318053, 'last_primogems' => 1, 'last_mora' => 2, 'group_by' => []],
            [[GameDiaryCurrency::PRIMOGEM, 8671], [GameDiaryCurrency::MORA, 7318053]],
        ];
        yield 'Honkai: Star Rail' => [
            HonkaiStarRailService::class,
            ['current_hcoin' => 13429, 'current_rails_pass' => 31, 'last_hcoin' => 1, 'last_rails_pass' => 2, 'group_by' => []],
            [[GameDiaryCurrency::STELLAR_JADE, 13429], [GameDiaryCurrency::STAR_RAIL_PASS, 31]],
        ];
        yield 'Zenless Zone Zero' => [
            ZenlessZoneZeroService::class,
            ['list' => [
                ['data_type' => 'PolychromesData', 'count' => 10080, 'data_name' => 'Polychrome'],
                ['data_type' => 'MatserTapeData', 'count' => 37, 'data_name' => 'Encrypted Master Tape'],
                ['data_type' => 'BooponsData', 'count' => 12, 'data_name' => 'Boopon'],
            ], 'income_components' => []],
            [[GameDiaryCurrency::POLYCHROME, 10080], [GameDiaryCurrency::MASTER_TAPE, 37]],
        ];
    }

    /**
     * @param array<string, mixed>                       $monthData
     * @param list<array{GameDiaryCurrency, int}> $totals
     */
    #[DataProvider('totals')]
    public function testTotalOfAMonth(string $class, array $monthData, array $totals): void
    {
        $service = $this->createService($class, ['data_month' => 11, 'month_data' => $monthData]);
        foreach ($totals as [$currency, $total]) {
            self::assertSame($total, $service->getDiaryTotal(self::account(), $currency, '11'));
        }
        self::assertStringEndsWith('/month_info', $this->requests[0]['path']);
        self::assertSame(['uid' => '700000001', 'region' => 'os_euro', 'month' => '11'], $this->requests[0]['query']);

        // Another shape is no total, not a total of zero
        foreach ([null, [], ['month_data' => null], ['month_data' => ['renamed' => 1]], ['month_data' => ['list' => null]]] as $data) {
            try {
                $this->createService($class, $data)->getDiaryTotal(self::account(), $totals[0][0], '11');
                self::fail('The total should have failed');
            } catch (RetrieveDiaryDataException $e) {
                self::assertSame('HoYoLAB answered without the total of the month.', $e->getMessage());
            }
        }
    }
}
