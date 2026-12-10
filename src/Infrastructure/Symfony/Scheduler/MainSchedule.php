<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Scheduler;

use App\Application\Command\AnonymizeExpiredAccounts;
use App\Application\Command\BackfillLegacyOrders;
use App\Application\Command\CheckBookingsToMarkPast;
use App\Application\Command\CheckExpiredBookings;
use App\Application\Command\CheckExpiredPayments;
use App\Application\Command\ExpireWaitlistOffers;
use App\Application\Command\ImportTransfersFromMail;
use App\Application\Command\IssueSubscriptionCharges;
use App\Application\Command\Notification\DailyLessonsReminder;
use App\Application\Command\PurgeOldFeedback;
use App\Application\Command\PurgeOldNotifications;
use App\Application\Command\RequestLessonFeedback;
use App\Application\Command\SampleResourceUsage;
use App\Application\Command\TriggerMatchPaymentForTransferForPastTransfers;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Contracts\Cache\CacheInterface;

// Discovered by mleczakm/swoole-bundle-scheduler via the scheduler.schedule_provider tag
// this attribute adds. Not consumed by a messenger:consume worker.
#[AsSchedule('main')]
final readonly class MainSchedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    /** @throws \DateInvalidTimeZoneException */
    #[\Override]
    public function getSchedule(): Schedule
    {
        return new Schedule()
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(
                RecurringMessage::every('5 minutes', new CallbackMessageProvider(static fn() => [new CheckExpiredPayments()])),
                // Cron rather than a second every('5 minutes'): the scheduler derives a message's id
                // from its trigger and provider, so two identical triggers collide ("Duplicated
                // schedule message"). Backstop for CheckExpiredPayments, so cadence matches it.
                RecurringMessage::cron(
                    '*/5 * * * *',
                    new CallbackMessageProvider(static fn() => [new CheckExpiredBookings()]),
                    new \DateTimeZone('Europe/Warsaw'),
                ),
                // Cron (not every()) so it doesn't collide with the 5-minute CheckExpiredPayments
                // trigger; a fresh referenceTime each run needs the callback provider.
                RecurringMessage::cron(
                    '*/10 * * * *',
                    new CallbackMessageProvider(static fn() => [new ExpireWaitlistOffers()]),
                    new \DateTimeZone('Europe/Warsaw'),
                ),
                RecurringMessage::every(30, new ImportTransfersFromMail()),
                // Container memory/fd/socket sample -> Sentry metrics + JSON log line, so a
                // slow leak between restarts is a time series, not just the last few /health
                // probes. See App\Application\CommandHandler\SampleResourceUsageHandler.
                RecurringMessage::every(60, new SampleResourceUsage()),
                RecurringMessage::cron(
                    '45 8 * * *',
                    new CallbackMessageProvider(static fn() => [new DailyLessonsReminder()]),
                    new \DateTimeZone('Europe/Warsaw'),
                ),
                RecurringMessage::every(60, new TriggerMatchPaymentForTransferForPastTransfers()),
                RecurringMessage::cron('5 * * * *', new CheckBookingsToMarkPast(), new \DateTimeZone('Europe/Warsaw')),
                RecurringMessage::cron('15 3 * * *', new PurgeOldNotifications(), new \DateTimeZone('Europe/Warsaw')),
                RecurringMessage::cron('25 3 * * *', new PurgeOldFeedback(), new \DateTimeZone('Europe/Warsaw')),
                // Evening, after the day's lessons: one rating request per family per week at most (see ProductFeedback).
                RecurringMessage::cron('30 19 * * *', new RequestLessonFeedback(), new \DateTimeZone('Europe/Warsaw')),
                RecurringMessage::cron(
                    '50 3 * * *',
                    new CallbackMessageProvider(static fn() => [new AnonymizeExpiredAccounts()]),
                    new \DateTimeZone('Europe/Warsaw'),
                ),
                RecurringMessage::cron('35 3 * * *', new BackfillLegacyOrders(100), new \DateTimeZone('Europe/Warsaw')),
                // Monthly-subscription invoicing. The handler no-ops unless there
                // are active subscriptions (only created behind the `subscriptions`
                // flag), so this is inert on prod.
                RecurringMessage::cron(
                    '20 4 1 * *',
                    new CallbackMessageProvider(static fn() => [new IssueSubscriptionCharges()]),
                    new \DateTimeZone('Europe/Warsaw'),
                ),
            );
    }
}
