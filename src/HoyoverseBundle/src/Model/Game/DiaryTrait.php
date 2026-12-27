<?php

namespace App\HoyoverseBundle\Model\Game;

use App\HoyoverseBundle\Entity\HoyoverseDiaryEntry;
use App\HoyoverseBundle\Exception\RetrieveDiaryDataException;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use Symfony\Component\HttpFoundation\Request;

/**
 * @mixin GameInterface
 * @mixin HasDiaryInterface
 */
trait DiaryTrait
{

    public function getDiaryTotal(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month): int
    {
        $body = $this->requestHoyolab(
            method: Request::METHOD_GET,
            url: $this->getUrlDiaryInfo(),
            auth: $account,
            query: [
                'uid' => $account->getGameProfile()->getGameUid(),
                'region' => $account->getGameProfile()->getRegion(),
                'month' => $month,
            ],
            exceptionClass: RetrieveDiaryDataException::class,
            extraHeaders: ['DS' => $this->getHoyolabUtils()->generateDS()]
        );

        $total = $this->readDiaryTotal($body['data']['month_data'] ?? [], $currency);

        return is_numeric($total) ? (int) $total : throw new RetrieveDiaryDataException('HoYoLAB answered without the total of the month.');
    }

    /**
     * The total of the currency in the `month_data` of `month_info`. HoYoLAB does not document this endpoint: the names
     * of the fields, and that the total is the exact sum of the entries, were checked with a real account on 2026-12-26.
     *
     * @param array<string, mixed> $monthData
     */
    abstract protected function readDiaryTotal(array $monthData, GameDiaryCurrency $currency): mixed;

    public function getDiaryItems(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month, int $currentPage = 1, int $pageSize = 100): array
    {
        $body = $this->requestHoyolab(
            method: Request::METHOD_GET,
            url: $this->getUrlDiaryDetail(),
            auth: $account,
            query: [
                'uid' => $account->getGameProfile()->getGameUid(),
                'region' => $account->getGameProfile()->getRegion(),
                'month' => $month,
                'type' => $currency->getApiType(),
                'current_page' => $currentPage,
                'page_size' => $pageSize,
            ],
            exceptionClass: RetrieveDiaryDataException::class,
            extraHeaders: ['DS' => $this->getHoyolabUtils()->generateDS()]
        );

        // Without the list, the page would look like the empty end of the month
        if (!\array_key_exists('list', $body['data'] ?? [])) {
            throw new RetrieveDiaryDataException('HoYoLAB answered without the list of the diary entries.');
        }

        return $this->getDenormalizer()->denormalize(
            $body['data']['list'] ?? [],
            $this->getDiaryItemClass() . '[]'
        );
    }

    public function getDiaryEntries(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month, string $period, int $currentPage = 1, int $pageSize = 100): array
    {
        $diaryEntries = [];
        $diaryItems = $this->getDiaryItems($account, $currency, $month, $currentPage, $pageSize);
        foreach ($diaryItems as $diaryItem) {
            $diaryEntry = $this->getObjectMapper()->map($diaryItem, HoyoverseDiaryEntry::class)
                ->setCurrency($currency)
                ->setPeriod($period);
            $diaryEntries[] = $diaryEntry;
        }
        return $diaryEntries;
    }

}