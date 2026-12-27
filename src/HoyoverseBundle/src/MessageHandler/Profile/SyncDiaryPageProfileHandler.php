<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasDiaryInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Service\Diary\DiaryMonthSync;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @implements AbstractProfileTaskMessageHandler<SyncDiaryPageProfileMessage>
 */
#[AsMessageHandler]
class SyncDiaryPageProfileHandler extends AbstractProfileTaskMessageHandler
{

    /**
     * Maximum number of records requested per API call.
     */
    private const int PAGE_SIZE = 100;

    /**
     * Dynamic jitter delay boundaries (in milliseconds) between consecutive page requests.
     */
    private const int DELAY_MIN_MS = 1500;
    private const int DELAY_MAX_MS = 2500;

    private HoyoverseDiaryMonthRepository $monthRepository;
    private DiaryMonthSync $monthSync;
    private MessageBusInterface $bus;

    #[Required]
    public function setMonthRepository(HoyoverseDiaryMonthRepository $monthRepository): void
    {
        $this->monthRepository = $monthRepository;
    }

    #[Required]
    public function setMonthSync(DiaryMonthSync $monthSync): void
    {
        $this->monthSync = $monthSync;
    }

    #[Required]
    public function setBus(MessageBusInterface $bus): void
    {
        $this->bus = $bus;
    }

    public function __invoke(SyncDiaryPageProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    /**
     * A page is a step of the sync of its month: skipped, the sync would stop there without a failure.
     */
    protected function skipsDuringMaintenance(): bool
    {
        return false;
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void
    {
        if (!$gameService instanceof HasDiaryInterface || !$message instanceof SyncDiaryPageProfileMessage) {
            return;
        }

        $profile = $accountData->getGameProfile();
        $month = $this->monthRepository->findMonth($profile, $message->getCurrency(), $message->getPeriod());

        // An earlier attempt saved this page and could not send the message of the next one
        if ($month?->isUnfinished() && $month->getPage() === $message->getPage() + 1) {
            $this->dispatchPage($message, $month->getPage());

            return;
        }

        if (!$month?->isUnfinished() || $month->getPage() !== $message->getPage()) {
            $this->logger->info(sprintf(
                'Diary page %d of %s (%s) of profile ID %d is not the next one of its sync: ignored.',
                $message->getPage(),
                $message->getPeriod(),
                $message->getCurrency()->value,
                $message->getGameProfileId()
            ));

            return;
        }

        $diaryEntries = $gameService->getDiaryEntries(
            $accountData,
            $message->getCurrency(),
            $message->getMonth(),
            $message->getPeriod(),
            $message->getPage(),
            self::PAGE_SIZE
        );
        $isLast = count($diaryEntries) < self::PAGE_SIZE;
        // The total of a month that is not over may have grown since its first page
        $officialTotal = $isLast && $this->monthSync->isOver($profile, $message->getPeriod(), $month->getStartedAt())
            ? $gameService->getDiaryTotal($accountData, $message->getCurrency(), $message->getMonth())
            : null;

        $this->monthSync->savePage($month, $diaryEntries, $isLast, $officialTotal);

        if (!$isLast) {
            $this->dispatchPage($message, $message->getPage() + 1);
        }
    }

    private function dispatchPage(SyncDiaryPageProfileMessage $message, int $page): void
    {
        $this->bus->dispatch(
            new SyncDiaryPageProfileMessage(
                $message->getGameProfileId(),
                $message->getCurrency(),
                $message->getMonth(),
                $message->getPeriod(),
                $page
            ),
            [new DelayStamp(random_int(self::DELAY_MIN_MS, self::DELAY_MAX_MS))]
        );
    }
}
