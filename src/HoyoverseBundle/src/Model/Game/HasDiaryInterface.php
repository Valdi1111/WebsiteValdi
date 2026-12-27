<?php

namespace App\HoyoverseBundle\Model\Game;

use App\HoyoverseBundle\Entity\HoyoverseDiaryEntry;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\Diary\GameDiaryItemInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;

/**
 * @template T of GameDiaryItemInterface
 */
interface HasDiaryInterface
{
    public function getUrlDiaryInfo(): string;

    public function getUrlDiaryDetail(): string;

    /**
     * @return class-string<T>
     */
    public function getDiaryItemClass(): string;

    public function getDiaryPeriod(\DateTimeInterface $date): string;

    /**
     * @return list<GameDiaryCurrency>
     */
    public function getDiaryCurrencies(): array;

    /**
     * What HoYoLAB says was earned in the month.
     */
    public function getDiaryTotal(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month): int;

    /**
     * @return array<T>
     */
    public function getDiaryItems(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month, int $currentPage = 1, int $pageSize = 100): array;

    /**
     * @return array<HoyoverseDiaryEntry>
     */
    public function getDiaryEntries(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month, string $period, int $currentPage = 1, int $pageSize = 100): array;
}