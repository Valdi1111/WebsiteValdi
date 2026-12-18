<?php

namespace App\ElementagamesBundle\Scheduler;

use App\GamesBundle\Scheduler\AbstractTaskScheduleProvider;
use Symfony\Component\Scheduler\Attribute\AsSchedule;

#[AsSchedule('elementagames')]
class ScheduleProvider extends AbstractTaskScheduleProvider
{
    protected function getProviderKey(): string
    {
        return 'elementagames';
    }
}
