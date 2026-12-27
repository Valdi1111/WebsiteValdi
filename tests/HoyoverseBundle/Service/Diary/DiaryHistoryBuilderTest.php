<?php

namespace App\Tests\HoyoverseBundle\Service\Diary;

use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Diary\DiaryMonthStatus;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Repository\HoyoverseDiaryEntryRepository;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Repository\HoyoversePullRepository;
use App\HoyoverseBundle\Service\Diary\DiaryHistoryBuilder;
use PHPUnit\Framework\TestCase;

class DiaryHistoryBuilderTest extends TestCase
{
    /**
     * @param array<string, array<string, int>>       $amounts  period => source => total
     * @param array<string, DiaryMonthStatus>         $statuses period => status
     *
     * @return array<string, mixed>
     */
    private function build(GameDiaryCurrency $currency, array $amounts, array $statuses = []): array
    {
        $profile = new HoyoverseGameProfile();
        $rows = [];
        foreach ($amounts as $period => $sources) {
            foreach ($sources as $source => $total) {
                // SUM() comes as a string
                $rows[] = ['period' => $period, 'actionName' => $source, 'total' => (string) $total];
            }
        }
        $entryRepository = $this->createMock(HoyoverseDiaryEntryRepository::class);
        $entryRepository->expects($this->once())->method('findMonthlySources')->with($profile, $currency, 12)->willReturn($rows);

        $months = [];
        foreach ($statuses as $period => $status) {
            $months[] = $month = new HoyoverseDiaryMonth($profile, $currency, $period);
            $month->finish($status, null, null, new \DateTimeImmutable());
            // The other currency of the same month is not the one asked for
            $months[] = $month = new HoyoverseDiaryMonth($profile, GameDiaryCurrency::MASTER_TAPE, $period);
            $month->finish(DiaryMonthStatus::Mismatch, null, null, new \DateTimeImmutable());
        }
        $monthRepository = $this->createStub(HoyoverseDiaryMonthRepository::class);
        $monthRepository->method('findByProfile')->willReturn($months);
        $pullRepository = $this->createStub(HoyoversePullRepository::class);
        $pullRepository->method('countByMonth')->willReturn(['2026-10' => 45]);

        return new DiaryHistoryBuilder($entryRepository, $monthRepository, $pullRepository)->build($profile, $currency);
    }

    public function testTheSmallerSourcesGoTogether(): void
    {
        $history = $this->build(GameDiaryCurrency::PRIMOGEM, [
            '2026-10' => ['Events' => 100, 'Quests' => 30, 'Other' => 900, 'Mail' => 20],
            '2026-11' => ['Events' => 50, 'Dailies' => 1800, 'Abyss' => 800, 'Chests' => 40, 'Achievements' => 5],
        ], ['2026-10' => DiaryMonthStatus::Complete, '2026-11' => DiaryMonthStatus::InProgress]);

        self::assertSame([
            'sources' => ['Dailies', 'Abyss', 'Events', 'Chests', 'Quests', 'Other'],
            'months' => [
                ['period' => '2026-10', 'complete' => true, 'total' => 1050, 'amounts' => [0, 0, 100, 0, 30, 920], 'pull_equivalent' => 6, 'pulls' => 45],
                ['period' => '2026-11', 'complete' => false, 'total' => 2695, 'amounts' => [1800, 800, 50, 40, 0, 5], 'pull_equivalent' => 16, 'pulls' => 0],
            ],
        ], $history);
    }

    public function testAPassIsAPullAndMoraBuysNone(): void
    {
        $history = $this->build(GameDiaryCurrency::STAR_RAIL_PASS, ['2026-10' => ['Store Purchase' => 10, 'Mail' => 3]]);
        self::assertSame(['Store Purchase', 'Mail'], $history['sources'], 'Nothing to put together');
        self::assertSame(13, $history['months'][0]['pull_equivalent']);

        $history = $this->build(GameDiaryCurrency::MORA, ['2026-10' => ['Mail' => 3000]]);
        self::assertNull($history['months'][0]['pull_equivalent']);
        self::assertSame(45, $history['months'][0]['pulls']);
    }

    public function testNoMonthYet(): void
    {
        self::assertSame(['sources' => [], 'months' => []], $this->build(GameDiaryCurrency::POLYCHROME, []));
    }
}
