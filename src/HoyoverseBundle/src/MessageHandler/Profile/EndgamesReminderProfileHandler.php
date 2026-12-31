<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Endgame\EndgameDefinition;
use App\GamesBundle\Model\Endgame\EndgameModeStatus;
use App\GamesBundle\Model\Endgame\EndgameReminder;
use App\GamesBundle\Model\Endgame\EndgameSettings;
use App\GamesBundle\Model\Endgame\EndgameTarget;
use App\GamesBundle\Model\Endgame\GameEndgame;
use App\GamesBundle\Model\Game\HasEndgamesInterface;
use App\GamesBundle\Presenter\EndgamesPresenter;
use App\GamesBundle\Service\Endgame\EndgameStatusBuilder;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\HoyoverseBundle\Message\Profile\EndgamesReminderProfileMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Reminds the endgame modes whose period ends within their configured window
 * (hoyoverse.endgames_reminder.<game>.<mode>.days_before_end) and that still need something according to the
 * profile's endgamesSettings (not played yet, or not at the maximum or the chosen difficulty). One notification per
 * profile, one row per mode.
 *
 * @implements AbstractProfileTaskMessageHandler<EndgamesReminderProfileMessage>
 */
#[AsMessageHandler]
class EndgamesReminderProfileHandler extends AbstractProfileTaskMessageHandler
{
    private ?ClockInterface $clock = null;

    private EndgamesPresenter $endgamesPresenter;

    private EndgameStatusBuilder $endgameStatusBuilder;

    /**
     * @var array<string, array<string, array{days_before_end: int}>>
     */
    private array $endgamesConfig = [];

    #[Required]
    public function setClock(ClockInterface $clock): void
    {
        $this->clock = $clock;
    }

    #[Required]
    public function setEndgamesPresenter(EndgamesPresenter $endgamesPresenter): void
    {
        $this->endgamesPresenter = $endgamesPresenter;
    }

    #[Required]
    public function setEndgameStatusBuilder(EndgameStatusBuilder $endgameStatusBuilder): void
    {
        $this->endgameStatusBuilder = $endgameStatusBuilder;
    }

    /**
     * @param array<string, array<string, array{days_before_end: int}>> $endgamesConfig game key => mode key => window
     */
    #[Required]
    public function setEndgamesConfig(
        #[Autowire(param: 'hoyoverse.endgames_reminder')]
        array $endgamesConfig
    ): void
    {
        $this->endgamesConfig = $endgamesConfig;
    }

    /**
     * Reminder window of a mode, in days of 24 hours.
     */
    public function getDaysBeforeEnd(string $gameKey, EndgameDefinition $definition): int
    {
        return $this->endgamesConfig[$gameKey][$definition->key]['days_before_end'] ?? $definition->defaultDaysBeforeEnd;
    }

    public function __invoke(EndgamesReminderProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    /**
     * Every mode is read on its own (EndgameStatusBuilder): one that cannot be read is left out with a warning and the
     * others are still reminded. Only when every mode requested fails, the first error is thrown, so an account-wide
     * problem is handled like in the other reminders: a private game record fails the task, a refused session ends it
     * quietly. Modes turned off are not requested. The modes are always requested again (fresh): a cached response could
     * predate a clear.
     */
    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void
    {
        if (!$gameService instanceof HasEndgamesInterface) {
            return;
        }

        $now = $this->getNow();
        $definitions = $gameService::getEndgameDefinitions();
        $settings = EndgameSettings::resolve($definitions, $accountData->getGameProfile()->getEndgamesSettings());

        $requested = array_values(array_filter(
            $definitions,
            static fn (EndgameDefinition $definition) => array_filter(
                $settings[$definition->key],
                static fn (EndgameTarget $target) => $target->reminder !== EndgameReminder::Off
            ) !== []
        ));

        $readout = $this->endgameStatusBuilder->read($gameService, $accountData, $requested, fresh: true);

        $modes = [];
        foreach ($readout->modes as $modeReadout) {
            if ($modeReadout->error !== null) {
                $this->logUnreadableMode($modeReadout->definition, $accountData, $modeReadout->error);
                continue;
            }

            $mode = $this->createModeToRemind(
                $gameService,
                $modeReadout->definition,
                $modeReadout->endgames,
                $settings[$modeReadout->definition->key],
                $accountData,
                $now
            );
            if ($mode !== null) {
                $modes[] = $mode;
            }
        }

        if ($readout->allFailed()) {
            throw $readout->getErrors()[0];
        }

        if ($modes === []) {
            return;
        }

        $notification = $this->endgamesPresenter->present(
            $accountData->getGameProfile(),
            $modes,
            $now,
            "Endgames Reminder",
            "Don't Forget to Do Your Endgames!"
        );

        $this->sendNotificationToAccountData($accountData, $notification);
    }

    /**
     * The mode as a row of the notification, its variants turned off left empty. Null when no variant needs a
     * reminder within the window.
     *
     * @param list<GameEndgame>            $endgames
     * @param array<string, EndgameTarget> $modeSettings variant key => target
     */
    private function createModeToRemind(
        GameInterface&HasEndgamesInterface $gameService,
        EndgameDefinition $definition,
        array $endgames,
        array $modeSettings,
        RuntimeAccountData $accountData,
        \DateTimeImmutable $now,
    ): ?EndgameModeStatus
    {
        $byVariant = [];
        foreach ($endgames as $endgame) {
            $byVariant[$endgame->getVariant()] = $endgame;
        }

        $toRemind = null;
        foreach ($definition->variants as $variant) {
            $endgame = $byVariant[$variant->key] ?? null;
            if ($endgame !== null && $endgame->needsReminder($modeSettings[$variant->key])) {
                $toRemind = $endgame;
                break;
            }
        }

        if ($toRemind === null) {
            return null;
        }

        // The variants of a mode share its period
        $endTime = $toRemind->getEndTime();
        if ($endTime === null) {
            $this->logger->info(sprintf(
                '[%s] End of the "%s" period unknown for profile ID %d: no reminder.',
                static::class,
                $definition->name,
                $accountData->getGameProfile()->getId()
            ));

            return null;
        }

        if (!$toRemind->endsWithin($now, $this->getDaysBeforeEnd($gameService::getEndgamesConfigKey(), $definition))) {
            return null;
        }

        return new EndgameModeStatus(
            $definition,
            $endgames,
            $endTime,
            array_keys(array_filter($modeSettings, static fn (EndgameTarget $target) => $target->reminder === EndgameReminder::Off)),
        );
    }

    private function logUnreadableMode(EndgameDefinition $definition, RuntimeAccountData $accountData, \Throwable $e): void
    {
        $profile = $accountData->getGameProfile();
        // Class and retcode only: the message and the response body can carry account data
        $this->logger->warning(sprintf(
            '%s could not be read, skipped by the endgames reminder: %s%s',
            $definition->name,
            $e::class,
            $e instanceof HoyolabException && $e->getHoyolabRetcode() !== null ? sprintf(' (retcode %d)', $e->getHoyolabRetcode()) : ''
        ), [
            'game_profile_id' => $profile->getId(),
            'uid' => $profile->getGameUid(),
            'region' => $profile->getRegion(),
        ]);
    }

    private function getNow(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
