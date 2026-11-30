<?php

namespace App\KurogamesBundle\Scheduler;

use App\GamesBundle\Scheduler\AbstractTaskScheduleProvider;
use Symfony\Component\Scheduler\Attribute\AsSchedule;

#[AsSchedule('kurogames')]
class ScheduleProvider extends AbstractTaskScheduleProvider
{
    protected function getProviderKey(): string
    {
        return 'kurogames';
    }
}
