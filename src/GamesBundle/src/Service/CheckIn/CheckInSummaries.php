<?php

namespace App\GamesBundle\Service\CheckIn;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Repository\UserRepository;
use App\GamesBundle\Message\CheckIn\SendCheckInSummaryMessage;
use App\GamesBundle\Message\CheckInMessageInterface;
use App\GamesBundle\Model\CheckIn\CheckInNotification;
use App\GamesBundle\Model\CheckIn\CheckInOutcome;
use App\GamesBundle\Model\CheckIn\CheckInSlot;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Repository\GamesSettingsRepository;
use App\GamesBundle\Service\Notification\GamesNotifier;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * One notification with the check-ins of all the games of a user, instead of one per game.
 *
 * A run opens a slot for each profile, and each check-in closes its own when it ends, also when Messenger gives up. The
 * summary goes when no slot of the user is open, a minute later: the batches of two providers start together, and
 * the first one may end before the second has opened its slots. After LIMIT_SECONDS it goes with what there is. A
 * check-in that ends even later has a summary of its own.
 */
class CheckInSummaries
{
    /** Task of the check-in that claims in the evening, and of the one that claims what is left the day after */
    public const string CHECK_IN = 'check_in';
    public const string MISSED_CHECK_IN = 'missed_check_in';

    /** The batch of the other provider opens its slots within this time, also when a request before it hangs for 20 seconds */
    private const int SETTLE_SECONDS = 60;

    /** The retries of a check-in take about 70 seconds */
    private const int LIMIT_SECONDS = 600;

    /** An unfinished summary is forgotten before the next run */
    private const int LIFETIME_SECONDS = 3600;

    public function __construct(
        #[Target('games.check_in_summaries.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $lockFactory,
        private readonly MessageBusInterface $bus,
        private readonly GameProfileRegistry $registry,
        private readonly UserRepository $userRepository,
        private readonly GamesSettingsRepository $settingsRepository,
        private readonly GamesNotifier $notifier,
        private readonly GameProfileEmbedFactory $embedFactory,
    ) {
    }

    /**
     * @return CheckInSlot|null null for a profile without a user, whose check-in tells nobody
     */
    public function open(string $task, GameProfileInterface $profile): ?CheckInSlot
    {
        $userId = $profile->getAccount()?->getUser()?->getId();
        if ($userId === null) {
            return null;
        }
        $slot = new CheckInSlot($task, $userId, (string) $this->registry->refOf($profile));

        $isFirst = $this->change($task, $userId, static function (array $lines) use ($slot, $profile): array {
            $lines[$slot->profile] = [
                'game' => (string) $profile->getGameName(),
                'player' => trim($profile->getNickname() . ' ' . $profile->getGameUid()),
                'open' => true,
                'isLate' => false,
                // A batch that runs again finds the reward claimed by the first check-in: its outcome stays
                'outcome' => $lines[$slot->profile]['outcome'] ?? null,
            ];

            return $lines;
        });
        if ($isFirst) {
            $this->bus->dispatch(new SendCheckInSummaryMessage($task, $userId, isLimit: true), [new DelayStamp(self::LIMIT_SECONDS * 1000)]);
        }

        return $slot;
    }

    /**
     * The first outcome counts, but a good one replaces a problem: a failed check-in can be retried by hand.
     *
     * @return bool false when the summary no longer waits for the slot, as for a failed check-in retried by hand
     */
    public function close(CheckInSlot $slot, CheckInOutcome $outcome): bool
    {
        $isAwaited = false;
        $ended = false;
        $this->change($slot->task, $slot->userId, static function (array $lines) use ($slot, $outcome, &$isAwaited, &$ended): array {
            $line = $lines[$slot->profile] ?? null;
            $isAwaited = $line !== null;
            if (!$isAwaited) {
                return $lines;
            }
            $previous = $line['outcome'];
            $isBetter = $previous === null || ($previous->problem && !$outcome->problem);
            $lines[$slot->profile] = ['open' => false, 'outcome' => $isBetter ? $outcome : $previous] + $line;
            $ended = $line['open'] && !in_array(true, array_column($lines, 'open'), true);

            return $lines;
        });

        if ($ended) {
            $this->bus->dispatch(new SendCheckInSummaryMessage($slot->task, $slot->userId, isLimit: false), [new DelayStamp(self::SETTLE_SECONDS * 1000)]);
        }

        return $isAwaited;
    }

    /**
     * Messenger has given up: nothing else closes the slot.
     */
    #[AsEventListener]
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($message instanceof CheckInMessageInterface && $message->getSlot() !== null && !$event->willRetry()) {
            $this->close($message->getSlot(), CheckInOutcome::problem('the check-in failed, claim it by hand'));
        }
    }

    #[AsMessageHandler]
    public function send(SendCheckInSummaryMessage $message): void
    {
        $user = $this->userRepository->find($message->userId);
        if ($user === null) {
            return;
        }

        // Sent before the lines are removed: Messenger tries again after a failure, and has to find them
        $this->change($message->task, $message->userId, function (array $lines) use ($message, $user): array {
            $open = array_filter($lines, static fn (array $line): bool => $line['open']);
            if ($open !== [] && !$message->isLimit) {
                return $lines;
            }
            $this->notify($user, $message->task, $lines);

            return array_map(static fn (array $line): array => ['isLate' => true] + $line, $open);
        });
    }

    /**
     * @param array<string, array{game: string, player: string, open: bool, isLate: bool, outcome: CheckInOutcome|null}> $lines
     */
    private function notify(User $user, string $task, array $lines): void
    {
        // How a check-in ended is news after a "no answer yet"
        $news = array_filter($lines, static fn (array $line): bool => $line['isLate'] || ($line['outcome']->isNews ?? true));
        // This run only claims what was left
        if ($task === self::MISSED_CHECK_IN) {
            $lines = $news;
        }
        $isProblem = static fn (array $line): bool => $line['outcome']->problem ?? true;
        $onlyProblems = $this->settingsRepository->getOrDefault($user)->getCheckInNotification() === CheckInNotification::Problems;
        if ($lines === [] || ($onlyProblems && !array_any($news, static fn (array $line): bool => $line['isLate'] || $isProblem($line)))) {
            return;
        }

        $this->notifier->sendToUser($user, new UniversalEmbed()
            ->setTitle($task === self::MISSED_CHECK_IN ? 'Missed Check-In' : 'Daily Check-In')
            ->setDescription(implode("\n", self::describe($lines)))
            ->setColor(array_any($lines, $isProblem) ? 0xED4245 : GameProfileEmbedFactory::COLOR)
            ->setTimestamp($this->embedFactory->now()));
    }

    /**
     * @param array<string, array{game: string, player: string, open: bool, isLate: bool, outcome: CheckInOutcome|null}> $lines
     *
     * @return list<string>
     */
    private static function describe(array $lines): array
    {
        $profilesPerGame = array_count_values(array_column($lines, 'game'));

        return array_values(array_map(static fn (array $line): string => sprintf(
            '%s **%s**%s: %s',
            match (true) {
                $line['outcome'] === null => '⏳',
                $line['outcome']->problem => '❌',
                default => '✅',
            },
            $line['game'],
            // The player only when it tells two profiles of the same game apart
            $profilesPerGame[$line['game']] > 1 ? sprintf(' (%s)', $line['player']) : '',
            $line['outcome']->text ?? 'no answer yet',
        ), $lines));
    }

    /**
     * @param \Closure(array<string, array{game: string, player: string, open: bool, isLate: bool, outcome: CheckInOutcome|null}>): array<string, array{game: string, player: string, open: bool, isLate: bool, outcome: CheckInOutcome|null}> $change
     *
     * @return bool whether there was no line before
     */
    private function change(string $task, int $userId, \Closure $change): bool
    {
        $key = sprintf('%s_%d', $task, $userId);
        $lock = $this->lockFactory->createLock('games_check_in_summary_' . $key);
        $lock->acquire(true);
        try {
            $item = $this->cache->getItem($key);
            $lines = $item->isHit() ? $item->get() : [];
            $this->cache->save($item->set($change($lines))->expiresAfter(self::LIFETIME_SECONDS));

            return $lines === [];
        } finally {
            $lock->release();
        }
    }
}
