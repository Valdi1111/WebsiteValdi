<?php

namespace App\HoyoverseBundle\Service\Diary;

use App\HoyoverseBundle\Entity\HoyoverseDiaryEntry;
use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Model\Diary\DiaryMonthStatus;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\Game\HasDiaryInterface;
use App\HoyoverseBundle\Repository\HoyoverseDiaryEntryRepository;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The syncs of the diary months: when one may start, from which page, and when its entries take the place of the old
 * ones (README of the bundle, "Diary Synchronization").
 *
 * The entries of a sync are staged, page by page, and the pages of the site do not read them. With the last page, one
 * transaction deletes the old entries and shows the staged ones, unless they do not add up and the old month is complete.
 */
class DiaryMonthSync
{
    /** Months HoYoLAB has, the current one included */
    private const int AVAILABLE_MONTHS = 3;

    /** HoYoLAB may add the last entries of a month late: it is over this long after its end */
    private const string LATE_ENTRIES_MARGIN = '12 hours';

    /** The daily task leaves alone a month whose entries did not add up this many times */
    private const int MAX_MISMATCHES = 3;

    /** Seconds between two currencies of the same game, about the time to download one */
    private const int STAGGER_SECONDS = 45;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HoyoverseDiaryMonthRepository $monthRepository,
        private readonly HoyoverseDiaryEntryRepository $entryRepository,
        private readonly HoyoverseServerTimezoneResolver $timezoneResolver,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> YYYY-MM, newest first: the first one is the current month on the server of the profile
     */
    public function getAvailablePeriods(HoyoverseGameProfile $profile): array
    {
        $current = $this->serverTime($profile, $this->clock->now())->modify('first day of this month');

        return array_map(
            static fn (int $months): string => $current->modify("-{$months} months")->format('Y-m'),
            range(0, self::AVAILABLE_MONTHS - 1),
        );
    }

    /**
     * Whether nothing can be added any more to a month, now or at another moment.
     */
    public function isOver(HoyoverseGameProfile $profile, string $period, ?\DateTimeImmutable $at = null): bool
    {
        return $period < $this->serverTime($profile, $at ?? $this->clock->now())->modify('-' . self::LATE_ENTRIES_MARGIN)->format('Y-m');
    }

    /**
     * Starts the sync of a month, or continues it from the page that failed. The caller sends the message.
     *
     * @return SyncDiaryPageProfileMessage|null null when a sync of this month is already running
     */
    public function start(HoyoverseGameProfile $profile, HasDiaryInterface $game, GameDiaryCurrency $currency, string $period): ?SyncDiaryPageProfileMessage
    {
        $lock = $this->lockFactory->createLock('hoyoverse_diary_sync_' . $profile->getId());
        $lock->acquire(true);

        try {
            $now = $this->clock->now();
            $month = $this->monthRepository->findMonth($profile, $currency, $period) ?? new HoyoverseDiaryMonth($profile, $currency, $period);
            if ($month->isRunning($now)) {
                return null;
            }

            // The pages of a month that was not over have moved since
            $resumes = $month->getPage() > 1 && $this->isOver($profile, $period, $month->getStartedAt());

            $this->entityManager->wrapInTransaction(function () use ($month, $resumes, $now): void {
                if ($resumes) {
                    $month->resume($now);
                } else {
                    $month->start($now);
                    $this->entryRepository->deleteStaged($month->getGameProfile(), $month->getCurrency(), $month->getPeriod());
                }
                $this->entityManager->persist($month);
            });
        } finally {
            $lock->release();
        }

        return new SyncDiaryPageProfileMessage(
            (int) $profile->getId(),
            $currency,
            $game->getDiaryPeriod(new \DateTimeImmutable($period . '-01')),
            $period,
            $month->getPage(),
        );
    }

    /**
     * Starts the sync of every month that is over, still available and not complete.
     *
     * @return list<SyncDiaryPageProfileMessage>
     */
    public function startIncompleteMonths(HoyoverseGameProfile $profile, HasDiaryInterface $game): array
    {
        $messages = [];
        // The oldest month is the first one that HoYoLAB drops
        foreach (array_reverse($this->getAvailablePeriods($profile)) as $period) {
            if (!$this->isOver($profile, $period)) {
                continue;
            }
            foreach ($game->getDiaryCurrencies() as $currency) {
                $month = $this->monthRepository->findMonth($profile, $currency, $period);
                if ($month !== null && ($month->isComplete() || $month->getMismatches() >= self::MAX_MISMATCHES)) {
                    continue;
                }
                $messages[] = $this->start($profile, $game, $currency, $period);
            }
        }

        return array_values(array_filter($messages));
    }

    /**
     * The messages with the delays that keep the requests to a game one after the other.
     *
     * @param list<SyncDiaryPageProfileMessage> $messages
     * @param int                               $before   how many messages of the same game were already sent
     *
     * @return list<Envelope>
     */
    public static function stagger(array $messages, int $before = 0): array
    {
        return array_map(
            static fn (SyncDiaryPageProfileMessage $message, int $i): Envelope => new Envelope(
                $message,
                $before + $i > 0 ? [new DelayStamp(($before + $i) * self::STAGGER_SECONDS * 1000)] : [],
            ),
            $messages,
            array_keys($messages),
        );
    }

    /**
     * Stages the entries of a page and moves the month to the next one, in one transaction. With the last page, the
     * staged entries of the month take the place of the old ones.
     *
     * @param list<HoyoverseDiaryEntry> $entries
     * @param int|null                  $officialTotal total of the month according to HoYoLAB, with the last page of a
     *                                                 month that is over: without it, the month is not complete
     */
    public function savePage(HoyoverseDiaryMonth $month, array $entries, bool $isLast, ?int $officialTotal = null): void
    {
        $profile = $month->getGameProfile();
        $currency = $month->getCurrency();
        $period = $month->getPeriod();
        $now = $this->clock->now();

        $this->entityManager->wrapInTransaction(function () use ($month, $entries, $isLast, $officialTotal, $profile, $currency, $period, $now): void {
            foreach ($entries as $entry) {
                // Not with addDiaryEntry(), which loads every entry of the profile
                $this->entityManager->persist($entry->setGameProfile($profile)->setStaged(true));
            }
            $month->nextPage($now);
            $this->entityManager->flush();

            if (!$isLast) {
                return;
            }

            $total = $this->entryRepository->sumStaged($profile, $currency, $period);
            [$status, $error] = match ($officialTotal) {
                null => [DiaryMonthStatus::InProgress, null],
                $total => [DiaryMonthStatus::Complete, null],
                default => [DiaryMonthStatus::Mismatch, \sprintf(
                    'The downloaded entries add up to %s, but the total of HoYoLAB is %s.',
                    number_format($total),
                    number_format($officialTotal),
                )],
            };
            if ($status === DiaryMonthStatus::Mismatch && $month->isComplete()) {
                $this->entryRepository->deleteStaged($profile, $currency, $period);
            } else {
                $this->entryRepository->publishStaged($profile, $currency, $period);
            }
            $month->finish($status, $officialTotal, $error, $now);
        });
    }

    /**
     * A page failed for the last time: Messenger does not try it again on its own.
     */
    #[AsEventListener]
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($message instanceof SyncDiaryPageProfileMessage && !$event->willRetry()) {
            $this->markFailed($message, $event->getThrowable());
        }
    }

    /**
     * Ends the sync of a month at a page that nothing will try again on its own.
     */
    public function markFailed(SyncDiaryPageProfileMessage $message, \Throwable $exception): void
    {
        if ($exception instanceof WrappedExceptionsInterface) {
            $exception = array_values($exception->getWrappedExceptions())[0] ?? $exception;
        }

        $this->monthRepository->markFailed(
            $message->getGameProfileId(),
            $message->getCurrency(),
            $message->getPeriod(),
            $message->getPage(),
            // An empty message of HoYoLAB leaves the ": " before it
            rtrim($exception->getMessage(), ': '),
            $this->clock->now(),
        );
    }

    private function serverTime(HoyoverseGameProfile $profile, \DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone($this->timezoneResolver->getServerTimezoneForProfile($profile));
    }
}
