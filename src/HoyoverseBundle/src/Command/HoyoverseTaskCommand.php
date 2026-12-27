<?php

namespace App\HoyoverseBundle\Command;

use App\GamesBundle\Command\AbstractTaskCommand;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Game\HasDailiesInterface;
use App\GamesBundle\Model\Game\HasEndgamesInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Model\Task\ManualTask;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Profile\DailiesReminderProfileMessage;
use App\HoyoverseBundle\Message\Profile\EndgamesReminderProfileMessage;
use App\HoyoverseBundle\Message\Profile\ExpeditionsCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\HoyolabCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\HoyolabMissedCheckInProfileMessage;
use App\HoyoverseBundle\Message\Profile\RealmCurrencyCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\ShopStatusCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\StaminaCheckProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\HoyoverseBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasDiaryInterface;
use App\HoyoverseBundle\Model\Game\HasExpeditionsInterface;
use App\HoyoverseBundle\Model\Game\HasHoyolabCheckInInterface;
use App\HoyoverseBundle\Model\Game\HasRealmCurrencyInterface;
use App\HoyoverseBundle\Model\Game\HasShopStatusInterface;
use App\HoyoverseBundle\Model\Game\HasStokenPullImportInterface;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\Diary\DiaryMonthSync;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * The per-profile messages skip the feature flags and the active flag: their handlers do not check them again. A
 * profile whose game lacks the capability of the task is skipped here, instead of being ignored by the handler.
 */
#[AsCommand(
    name: 'hoyoverse:task',
    description: 'Run a HoYoverse scheduled task now (check-in, codes, reminders, diary and pulls sync, cookie renewal, banner catalogs), for every eligible profile or for given profiles'
)]
class HoyoverseTaskCommand extends AbstractTaskCommand
{
    /** Seconds between the banners of a per-profile pulls sync, as the "Sync" button of the pulls page */
    private const int PULLS_BANNER_STAGGER_SECONDS = 15;

    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameId
     * @param array<string, array{enabled: bool, message_class: string, cron: ?string, regional: bool, jitter?: ?int}> $scheduledTasks
     * @param array<string, string> $regions
     */
    public function __construct(
        private readonly HoyoverseGameProfileRepository $profileRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly PullOperationTracker $operationTracker,
        private readonly DiaryMonthSync $diaryMonthSync,
        #[AutowireLocator(services: 'hoyoverse.game.id', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameId,
        #[Autowire(param: 'hoyoverse.tasks')]
        private readonly array $scheduledTasks,
        #[Autowire(param: 'hoyoverse.timezones')]
        private readonly array $regions,
    ) {
        parent::__construct();
    }

    protected function getProviderKey(): string
    {
        return 'hoyoverse';
    }

    protected function getProviderName(): string
    {
        return 'HoYoverse';
    }

    protected function getScheduledTasks(): array
    {
        return $this->scheduledTasks;
    }

    protected function getRegions(): array
    {
        return $this->regions;
    }

    protected function getProfileRepository(): HoyoverseGameProfileRepository
    {
        return $this->profileRepository;
    }

    protected function getMessageBus(): MessageBusInterface
    {
        return $this->messageBus;
    }

    protected function getManualTasks(): array
    {
        // One message built from the profile id, for the games with the capability
        $when = fn (string $capability, string $messageClass): \Closure => fn (GameProfileInterface $profile): array => $this->getGame($profile) instanceof $capability
            ? [new $messageClass((int) $profile->getId())]
            : [];

        return [
            'hoyolab_check_in' => new ManualTask(
                'HoYoLAB daily check-in: claims the reward and notifies the result',
                $when(HasHoyolabCheckInInterface::class, HoyolabCheckInProfileMessage::class),
                'Notifies also when the reward was already claimed',
            ),
            'hoyolab_missed_check_in' => new ManualTask(
                'Second check-in pass: claims the reward if it is still unclaimed',
                $when(HasHoyolabCheckInInterface::class, HoyolabMissedCheckInProfileMessage::class),
                'Notifies only a reward claimed by this run',
            ),
            'code_redeem' => new ManualTask(
                'Redeem the new promo codes on every eligible profile',
                note: 'Batch only (each code is a message); HI3 and Tears of Themis only get a notification to redeem by hand',
            ),
            'stamina' => new ManualTask(
                'Stamina reminder: notifies when stamina is within the profile threshold',
                $when(HasStaminaInterface::class, StaminaCheckProfileMessage::class),
                'GI, HSR, ZZZ; game notes are cached for 5 minutes',
            ),
            'expedition' => new ManualTask(
                'Expeditions reminder: notifies when every expedition is done',
                $when(HasExpeditionsInterface::class, ExpeditionsCheckProfileMessage::class),
                'GI, HSR',
            ),
            'realm_currency' => new ManualTask(
                'Serenitea Pot reminder: notifies when the realm currency is within the threshold',
                $when(HasRealmCurrencyInterface::class, RealmCurrencyCheckProfileMessage::class),
                'GI only',
            ),
            'shop_status' => new ManualTask(
                'Video store reminder: notifies when the shop has finished selling',
                $when(HasShopStatusInterface::class, ShopStatusCheckProfileMessage::class),
                'ZZZ only',
            ),
            'mimo' => new ManualTask(
                'Traveling Mimo automation (HSR, ZZZ)',
                note: 'Not implemented yet: no game supports it and the handler does nothing',
            ),
            'hilichurl' => new ManualTask(
                'Hilichurl Machine Workshop automation (GI)',
                note: 'Not implemented yet: no game supports it and the handler does nothing',
            ),
            'sync_diary' => new ManualTask(
                'Diary sync of the finished months that are not complete, one page chain per currency',
                $this->createDiarySyncMessages(...),
                'GI, HSR, ZZZ; per profile: the last finished month, also when it is complete',
            ),
            'sync_pulls' => new ManualTask(
                'Pulls history sync with the stoken_v2, one page chain per banner',
                $this->createPullsSyncMessages(...),
                \sprintf('GI, ZZZ; per profile: tracked like the "Sync" button, banners %d s apart', self::PULLS_BANNER_STAGGER_SECONDS),
            ),
            'pulls_reminder' => new ManualTask(
                'Pulls import reminder: notifies when the pulls were not imported for the days chosen in the profile (30 by default)',
                note: 'Batch only; skips the profiles with the automatic sync on, and those without a recorded import. Repeated after the same days',
            ),
            'update_cookie' => new ManualTask(
                'Renew the cookies of every account with an stoken_v2',
                note: 'Per account: batch only',
            ),
            'gi_catalog_update' => new ManualTask(
                'Rebuild the Genshin Impact banner catalog (phases and rate-ups) from irminsul.gg',
                note: 'Same as hoyoverse:gi-catalog:update',
            ),
            'hsr_catalog_update' => new ManualTask(
                'Rebuild the Honkai: Star Rail banner catalog (phases and rate-ups) from irminsul.gg',
                note: 'Same as hoyoverse:hsr-catalog:update',
            ),
            'zzz_catalog_update' => new ManualTask(
                'Rebuild the Zenless Zone Zero banner catalog (phases and rate-ups) from irminsul.gg',
                note: 'Same as hoyoverse:zzz-catalog:update',
            ),
            'dailies_reminder' => new ManualTask(
                'Dailies reminder: notifies when dailies are left',
                $when(HasDailiesInterface::class, DailiesReminderProfileMessage::class),
            ),
            'weeklies_reminder' => new ManualTask(
                'Weeklies reminder: notifies when weeklies are left',
                $when(HasWeekliesInterface::class, WeekliesReminderProfileMessage::class),
            ),
            'endgames_reminder' => new ManualTask(
                'Endgames reminder: notifies when an endgame mode ends soon and still needs clearing',
                $when(HasEndgamesInterface::class, EndgamesReminderProfileMessage::class),
                'GI, HSR, ZZZ; following the endgames settings of the profile',
            ),
        ];
    }

    /**
     * Without this, the month would stay running, and refuse another sync, until it counts as stalled.
     */
    protected function onDispatchFailed(object $message, \Throwable $exception): void
    {
        if ($message instanceof SyncDiaryPageProfileMessage) {
            $this->diaryMonthSync->markFailed($message, $exception);
        }
    }

    private function getGame(GameProfileInterface $profile): ?GameInterface
    {
        \assert($profile instanceof HoyoverseGameProfile);

        $gameId = $profile->getGameId();

        return $gameId !== null && $this->locatorByGameId->has($gameId) ? $this->locatorByGameId->get($gameId) : null;
    }

    /**
     * The last month that is over, for each currency not being synced already.
     *
     * @return list<object>
     */
    private function createDiarySyncMessages(GameProfileInterface $profile): array
    {
        $game = $this->getGame($profile);
        if (!$game instanceof HasDiaryInterface) {
            return [];
        }

        \assert($profile instanceof HoyoverseGameProfile);
        $period = array_find(
            $this->diaryMonthSync->getAvailablePeriods($profile),
            fn (string $period): bool => $this->diaryMonthSync->isOver($profile, $period),
        );

        return DiaryMonthSync::stagger(array_values(array_filter(array_map(
            fn (GameDiaryCurrency $currency) => $this->diaryMonthSync->start($profile, $game, $currency, $period),
            $game->getDiaryCurrencies(),
        ))));
    }

    /**
     * Starts a tracked sync operation and returns the first page message of each banner, as the pulls "Sync" button.
     *
     * @return list<object>
     */
    private function createPullsSyncMessages(GameProfileInterface $profile): array
    {
        $game = $this->getGame($profile);
        if (!$game instanceof HasStokenPullImportInterface) {
            return [];
        }

        $bannerTypes = $game->getGachaConfig()->getBannerTypes();
        $operation = $this->operationTracker->startSyncOperation((int) $profile->getId(), null, PullOperationKind::STOKEN_SYNC, $bannerTypes);

        $messages = [];
        $delaySeconds = 0;
        foreach (array_keys($bannerTypes) as $gachaType) {
            $message = new SyncPullsPageProfileMessage((int) $profile->getId(), (string) $gachaType, '0', null, [], (string) $operation['id']);
            $messages[] = $delaySeconds > 0 ? new Envelope($message, [new DelayStamp($delaySeconds * 1000)]) : $message;
            $delaySeconds += self::PULLS_BANNER_STAGGER_SECONDS;
        }

        return $messages;
    }
}
