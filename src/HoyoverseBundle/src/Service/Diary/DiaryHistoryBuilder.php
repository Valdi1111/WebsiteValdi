<?php

namespace App\HoyoverseBundle\Service\Diary;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Repository\HoyoverseDiaryEntryRepository;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Repository\HoyoversePullRepository;

/**
 * What a currency gave in the last months stored, by source, next to the pulls of the same months.
 */
class DiaryHistoryBuilder
{
    private const int MONTHS = 12;

    /** Sources with their own part of the bars: the others go together */
    private const int SOURCES = 5;

    /** Also the name that HoYoLAB and the queries give to the entries without a source */
    private const string OTHER = 'Other';

    public function __construct(
        private readonly HoyoverseDiaryEntryRepository $entryRepository,
        private readonly HoyoverseDiaryMonthRepository $monthRepository,
        private readonly HoyoversePullRepository $pullRepository,
    ) {
    }

    /**
     * @return array{
     *     sources: list<string>,
     *     months: list<array{period: string, complete: bool, total: int, amounts: list<int>, pull_equivalent: ?int, pulls: int}>,
     * } `sources`: the largest first, "Other" last. `months`: oldest first, their `amounts` in the order of `sources`
     */
    public function build(HoyoverseGameProfile $profile, GameDiaryCurrency $currency): array
    {
        $byMonth = [];
        $bySource = [];
        foreach ($this->entryRepository->findMonthlySources($profile, $currency, self::MONTHS) as $row) {
            $byMonth[$row['period']][$row['actionName']] = (int) $row['total'];
            $bySource[$row['actionName']] = ($bySource[$row['actionName']] ?? 0) + (int) $row['total'];
        }

        arsort($bySource);
        $sources = \array_slice(array_keys(array_diff_key($bySource, [self::OTHER => true])), 0, self::SOURCES);
        $hasOther = \count($bySource) > \count($sources);

        $complete = [];
        foreach ($this->monthRepository->findByProfile($profile) as $month) {
            if ($month->getCurrency() === $currency) {
                $complete[$month->getPeriod()] = $month->isComplete();
            }
        }
        $pulls = $this->pullRepository->countByMonth($profile);
        $pullPrice = $currency->getPullPrice();

        $months = [];
        foreach ($byMonth as $period => $amounts) {
            $total = array_sum($amounts);
            $ownParts = array_map(static fn (string $source): int => $amounts[$source] ?? 0, $sources);
            $months[] = [
                'period' => $period,
                'complete' => $complete[$period] ?? false,
                'total' => $total,
                'amounts' => $hasOther ? [...$ownParts, $total - array_sum($ownParts)] : $ownParts,
                'pull_equivalent' => $pullPrice !== null ? intdiv($total, $pullPrice) : null,
                'pulls' => $pulls[$period] ?? 0,
            ];
        }

        return ['sources' => $hasOther ? [...$sources, self::OTHER] : $sources, 'months' => $months];
    }
}
