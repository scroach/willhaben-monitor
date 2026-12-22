<?php

namespace App\Scheduler;

use App\Entity\ListingSource;
use App\Message\FetchAllListingsMessage;
use App\Message\RefreshProxiesMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule('default')]
class DefaultScheduleProvider implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        // Listing scrapes run on interval-based daily triggers (no fixed clock hour),
        // so anchor proxy refresh at 02:00 server time to keep it in an off-peak window.
        return (new Schedule())->add(
            RecurringMessage::every('1 day', new FetchAllListingsMessage(ListingSource::WILLHABEN)),
            RecurringMessage::every('1 day', new FetchAllListingsMessage(ListingSource::IMMOBILIENSCOUT24)),
            RecurringMessage::every('1 day', new RefreshProxiesMessage(), new \DateTimeImmutable('today 02:00')),
        );
    }
}