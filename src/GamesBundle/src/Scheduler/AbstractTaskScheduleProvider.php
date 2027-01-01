<?php

namespace App\GamesBundle\Scheduler;

use App\GamesBundle\Messenger\MessageTransport;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Builds a provider schedule from its `<provider>.tasks` and `<provider>.timezones` parameters
 * (see GameTasksConfiguration). Messages are redispatched to the transport of their #[AsMessage], the one named after the
 * provider when they have none.
 *
 * Subclasses only declare #[AsSchedule('<provider>')] and the provider key.
 */
abstract class AbstractTaskScheduleProvider implements ScheduleProviderInterface
{
    public function __construct(
        private readonly ParameterBagInterface $params,
    ) {
    }

    abstract protected function getProviderKey(): string;

    public function getSchedule(): Schedule
    {
        $providerKey = $this->getProviderKey();
        $schedule = new Schedule();

        /** @var array<string, array{enabled: bool, message_class: string, cron: ?string, regional: bool}> $crons */
        $crons = $this->params->get($providerKey . '.tasks');
        /** @var array<string, string> $timezones region key => IANA timezone */
        $timezones = $this->params->get($providerKey . '.timezones');

        foreach ($crons as $taskConfig) {
            if (!$taskConfig['enabled'] || empty($taskConfig['cron'])) {
                continue;
            }

            $messageClass = $taskConfig['message_class'];
            $cronExpression = $taskConfig['cron'];

            if ($taskConfig['regional'] ?? false) {
                // Regional task: one cron for each timezone target
                foreach ($timezones as $regionKey => $timeZoneString) {
                    $message = new $messageClass($regionKey);
                    $schedule->add(
                        RecurringMessage::cron(
                            $cronExpression,
                            new RedispatchMessage($message, MessageTransport::of($message, $providerKey)),
                            new \DateTimeZone($timeZoneString)
                        )
                    );
                }
            } else {
                // Global task: single cron
                $message = new $messageClass();
                $schedule->add(
                    RecurringMessage::cron(
                        $cronExpression,
                        new RedispatchMessage($message, MessageTransport::of($message, $providerKey))
                    )
                );
            }
        }

        return $schedule;
    }
}
