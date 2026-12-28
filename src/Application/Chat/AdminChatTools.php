<?php

declare(strict_types=1);

namespace App\Application\Chat;

use App\Application\Command\ImportTransfersFromMail;
use App\Application\Query\Lesson\TodayLessonsQuery;
use App\Application\Repository\BookingRepositoryInterface;
use App\Application\Repository\LessonRepositoryInterface;
use App\Application\Repository\LessonSearchInterface;
use App\Application\Repository\PaymentRepositoryInterface;
use App\Application\Repository\SeriesRepositoryInterface;
use App\Application\Repository\TransferRepositoryInterface;
use App\Application\Repository\UserRepositoryInterface;
use App\Application\Service\BookingFactory;
use App\Application\Service\InAppNotificationService;
use App\Application\Service\Payment\PaymentCodeGenerator;
use App\Application\UseCase\ToggleLessonCancellation;
use App\Application\Workflow\PaymentStateMachineInterface;
use App\Entity\Booking;
use App\Entity\Lesson;
use App\Entity\NotificationSeverity;
use App\Entity\Payment;
use App\Entity\PaymentCode;
use App\Entity\PaymentMethod;
use App\Entity\Series;
use App\Entity\TicketOption;
use App\Entity\TicketReschedulePolicy;
use App\Entity\TicketType;
use App\Entity\User;
use App\Message\CancelLessonBooking;
use App\Message\RefundLessonBooking;
use App\Message\RescheduleLessonBooking;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Ulid;

#[AutoconfigureTag('app.chat_tool_provider')]
final readonly class AdminChatTools implements ChatToolProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private LessonRepositoryInterface $lessonRepository,
        private LessonSearchInterface $lessonQueries,
        private BookingRepositoryInterface $bookingRepository,
        private PaymentRepositoryInterface $paymentRepository,
        private TransferRepositoryInterface $transferRepository,
        private UserRepositoryInterface $userRepository,
        private SeriesRepositoryInterface $seriesRepository,
        private TodayLessonsQuery $todayLessonsQuery,
        private PaymentStateMachineInterface $paymentStateMachine,
        private ToggleLessonCancellation $toggleLessonCancellation,
        private LessonPresenter $presenter,
        private InAppNotificationService $inAppNotificationService,
        private BookingFactory $bookingFactory,
        private PaymentCodeGenerator $paymentCodeGenerator,
    ) {}

    #[\Override]
    public function definitions(): array
    {
        return [
            ...$this->scheduleDefinitions(),
            ...$this->lessonSettingsDefinitions(),
            ...$this->seriesDefinitions(),
            ...$this->bookingSearchDefinitions(),
            ...$this->bookingLessonDefinitions(),
            ...$this->paymentDefinitions(),
            ...$this->userLookupDefinitions(),
            ...$this->staffRoleDefinitions(),
            ...$this->userMessagingDefinitions(),
        ];
    }

    /**
     * Read-only lesson schedule inspection.
     *
     * @return list<ToolDefinition>
     */
    private function scheduleDefinitions(): array
    {
        return [
            new ToolDefinition(
                'admin.today_schedule',
                'List today’s lessons with attendee counts (admin schedule).',
                [
                    'type' => 'object',
                    'properties' => [
                        'date' => [
                            'type' => 'string',
                            'description' => 'YYYY-MM-DD, defaults to today',
                        ],
                    ],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.list_lessons',
                'List lessons for a week (admin ops). Optional query/week. For age-filtered public catalog use user.list_upcoming_lessons.',
                [
                    'type' => 'object',
                    'properties' => [
                        'week' => [
                            'type' => 'string',
                            'description' => 'Week start YYYY-MM-DD',
                        ],
                        'include_cancelled' => [
                            'type' => 'boolean',
                        ],
                        'query' => [
                            'type' => 'string',
                        ],
                        'limit' => [
                            'type' => 'integer',
                        ],
                    ],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.get_lesson',
                'Get lesson details for admin ops.',
                [
                    'type' => 'object',
                    'properties' => [
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['lesson_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
        ];
    }

    /**
     * Per-lesson toggles and capacity/waitlist settings.
     *
     * @return list<ToolDefinition>
     */
    private function lessonSettingsDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.toggle_lesson',
                'Toggle lesson status between active and cancelled.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'lesson_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.update_lesson_capacity',
                'Set lesson capacity (spots).',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                        'capacity' => [
                            'type' => 'integer',
                            'minimum' => 1,
                        ],
                    ],
                    'required' => ['confirm', 'lesson_id', 'capacity'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.set_lesson_waitlist',
                'Enable, disable or reset the waitlist for one lesson. "inherit" follows the global '
                . 'waitlist feature flag; "off" disables the waitlist for this lesson only.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                        'mode' => [
                            'type' => 'string',
                            'enum' => ['on', 'off', 'inherit'],
                        ],
                    ],
                    'required' => ['confirm', 'lesson_id', 'mode'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * Series listing and editing.
     *
     * @return list<ToolDefinition>
     */
    private function seriesDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.list_series',
                'List series in a date range.',
                [
                    'type' => 'object',
                    'properties' => [
                        'week' => [
                            'type' => 'string',
                            'description' => 'Week start YYYY-MM-DD',
                        ],
                        'include_cancelled' => [
                            'type' => 'boolean',
                        ],
                    ],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.update_series',
                'Replace ticket options for a series.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'series_id' => [
                            'type' => 'string',
                        ],
                        'ticket_options' => [
                            'type' => 'array',
                            'description' => 'Optional full replacement of ticket options',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'type' => [
                                        'type' => 'string',
                                        'enum' => ['one_time', 'carnet_4'],
                                    ],
                                    'amount' => [
                                        'type' => 'string',
                                    ],
                                    'currency' => [
                                        'type' => 'string',
                                    ],
                                    'description' => [
                                        'type' => 'string',
                                    ],
                                    'reschedule_policy' => [
                                        'type' => 'string',
                                    ],
                                ],
                                'required' => ['type', 'amount'],
                            ],
                        ],
                    ],
                    'required' => ['confirm', 'series_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.clone_template_lesson',
                'Create a new lesson occurrence by cloning a template lesson. Requires template_lesson_id ULID, schedule (ISO datetime), confirm=true. Not for listing workshops — use user.list_upcoming_lessons.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'template_lesson_id' => [
                            'type' => 'string',
                            'description' => 'ULID of an existing lesson to copy',
                        ],
                        'schedule' => [
                            'type' => 'string',
                            'description' => 'ISO datetime for the new occurrence',
                        ],
                        'capacity' => [
                            'type' => 'integer',
                        ],
                    ],
                    'required' => ['confirm', 'template_lesson_id', 'schedule'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * Booking search, creation and payment confirmation.
     *
     * @return list<ToolDefinition>
     */
    private function bookingSearchDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.list_bookings',
                'Search bookings by status or user email fragment.',
                [
                    'type' => 'object',
                    'properties' => [
                        'status' => [
                            'type' => 'string',
                        ],
                        'query' => [
                            'type' => 'string',
                        ],
                        'limit' => [
                            'type' => 'integer',
                        ],
                    ],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.create_booking',
                'Create a booking for a user. ALWAYS ask the admin how it is paid and pass "payment": '
                . '"paid" = money already received (booking active, payment recorded as paid); '
                . '"send_code" = will be paid by BLIK/transfer (booking stays pending with a payment code — '
                . 'relay the returned BLIK instruction; auto-cancels if unpaid within 30 minutes; bank transfers must be express transfers); '
                . '"on_site" = will be paid in person (booking active, payment stays pending, method pay-on-place). '
                . 'price_override sets a custom amount (comp/discount); omit to charge the ticket option price.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                        'email' => [
                            'type' => 'string',
                        ],
                        'name' => [
                            'type' => 'string',
                        ],
                        'ticket_type' => [
                            'type' => 'string',
                            'enum' => ['one_time', 'carnet_4'],
                        ],
                        'payment' => [
                            'type' => 'string',
                            'enum' => ['paid', 'send_code', 'on_site'],
                            'description' => 'How the booking is paid — ask the admin, do not assume.',
                        ],
                        'price_override' => [
                            'type' => 'string',
                            'description' => 'Optional custom amount, e.g. "90.00". Defaults to the ticket option price.',
                        ],
                        'notes' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'lesson_id', 'email', 'ticket_type', 'payment'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.mark_booking_paid',
                'Mark booking payment as paid.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'booking_id' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'booking_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * Lesson-level booking mutations (cancel, refund, reschedule).
     *
     * @return list<ToolDefinition>
     */
    private function bookingLessonDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.cancel_lesson',
                'Cancel a lesson on any booking (admin).',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'booking_id' => [
                            'type' => 'string',
                        ],
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                        'reason' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'booking_id', 'lesson_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.refund_lesson',
                'Refund a lesson on any booking (admin).',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'booking_id' => [
                            'type' => 'string',
                        ],
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                        'reason' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'booking_id', 'lesson_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.reschedule_lesson',
                'Reschedule any booking lesson (admin).',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'booking_id' => [
                            'type' => 'string',
                        ],
                        'lesson_id' => [
                            'type' => 'string',
                        ],
                        'new_lesson_id' => [
                            'type' => 'string',
                        ],
                        'reason' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'booking_id', 'lesson_id', 'new_lesson_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * Payments and bank transfers.
     *
     * @return list<ToolDefinition>
     */
    private function paymentDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.list_payments',
                'List pending payments, optional search.',
                [
                    'type' => 'object',
                    'properties' => [
                        'search' => [
                            'type' => 'string',
                        ],
                    ],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.list_unmatched_transfers',
                'List bank transfers not yet assigned to a payment.',
                [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.assign_transfer',
                'Assign an unmatched transfer to a pending payment and mark paid.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'transfer_id' => [
                            'type' => 'integer',
                        ],
                        'payment_id' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'transfer_id', 'payment_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.reject_transfer',
                'Reject/delete an unmatched transfer.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'transfer_id' => [
                            'type' => 'integer',
                        ],
                    ],
                    'required' => ['confirm', 'transfer_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.trigger_import_transfers',
                'Trigger IMAP bank-transfer import.',
                [
                    'type' => 'object',
                    'properties' => [...$confirm],
                    'required' => ['confirm'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * User lookup.
     *
     * @return list<ToolDefinition>
     */
    private function userLookupDefinitions(): array
    {
        return [
            new ToolDefinition(
                'admin.search_users',
                'Search users by name or email.',
                [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['query'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
            new ToolDefinition(
                'admin.get_user',
                'Get user profile, children and booking summary.',
                [
                    'type' => 'object',
                    'properties' => [
                        'user_id' => [
                            'type' => 'integer',
                        ],
                        'email' => [
                            'type' => 'string',
                        ],
                    ],
                ],
                permissions: new ToolPermissions(requiresAdmin: true),
            ),
        ];
    }

    /**
     * Staff role assignment.
     *
     * @return list<ToolDefinition>
     */
    private function staffRoleDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.assign_series_instructor',
                'Assign a user as instructor (host) of a whole workshop series, so every occurrence of the series lists them. Identify the user by user_id or email. Does not change roles — use admin.grant_host_role so the instructor can also see the staff schedule.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'series_id' => [
                            'type' => 'string',
                            'description' => 'Series ULID (see admin.list_series)',
                        ],
                        'user_id' => [
                            'type' => 'integer',
                        ],
                        'email' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'series_id'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.grant_host_role',
                'Promote a user to ROLE_HOST (workshop instructor access). Existing roles are kept. Identify the user by user_id or email.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'user_id' => [
                            'type' => 'integer',
                        ],
                        'email' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * Operational email opt-in and in-app user notifications.
     *
     * @return list<ToolDefinition>
     */
    private function userMessagingDefinitions(): array
    {
        $confirm = self::confirmProperty();

        return [
            new ToolDefinition(
                'admin.set_operational_emails',
                'Opt a user in or out of operational admin emails (daily summary, new users, bookings, payments, transfers). Every ROLE_ADMIN receives them by default. Identify the user by user_id or email.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'enabled' => [
                            'type' => 'boolean',
                            'description' => 'true = receive operational emails, false = opt out',
                        ],
                        'user_id' => [
                            'type' => 'integer',
                        ],
                        'email' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => ['confirm', 'enabled'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
            new ToolDefinition(
                'admin.notify_user',
                'Send an in-app notification to a user.',
                [
                    'type' => 'object',
                    'properties' => [
                        ...$confirm,
                        'user_id' => [
                            'type' => 'integer',
                        ],
                        'email' => [
                            'type' => 'string',
                        ],
                        'title' => [
                            'type' => 'string',
                        ],
                        'body' => [
                            'type' => 'string',
                        ],
                        'url' => [
                            'type' => 'string',
                        ],
                        'severity' => [
                            'type' => 'string',
                            'enum' => array_map(
                                static fn(NotificationSeverity $s) => $s->value,
                                NotificationSeverity::cases(),
                            ),
                        ],
                    ],
                    'required' => ['confirm', 'title'],
                ],
                permissions: new ToolPermissions(requiresAdmin: true, requiresConfirm: true),
            ),
        ];
    }

    /**
     * @return array{confirm: array{type: string, description: string}}
     */
    private static function confirmProperty(): array
    {
        return [
            'confirm' => [
                'type' => 'boolean',
                'description' => 'Must be true to execute the mutation',
            ],
        ];
    }

    #[\Override]
    public function supports(string $name): bool
    {
        return str_starts_with($name, 'admin.');
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     * @throws \ValueError
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \Random\RandomException
     * @throws \Brick\Math\Exception\MathException
     */
    #[\Override]
    public function call(string $name, ChatActor $actor, array $arguments): ToolResult
    {
        try {
            $args = new ToolArguments($arguments);

            return match ($name) {
                'admin.today_schedule' => $this->todaySchedule($args),
                'admin.list_lessons' => $this->listLessons($args),
                'admin.get_lesson' => $this->getLesson($args),
                'admin.toggle_lesson' => $this->toggleLesson($args),
                'admin.update_lesson_capacity' => $this->updateCapacity($args),
                'admin.set_lesson_waitlist' => $this->setLessonWaitlist($args),
                'admin.list_series' => $this->listSeries($args),
                'admin.update_series' => $this->updateSeries($args),
                'admin.clone_template_lesson' => $this->cloneTemplateLesson($args),
                'admin.list_bookings' => $this->listBookings($args),
                'admin.create_booking' => $this->createBooking($args),
                'admin.mark_booking_paid' => $this->markBookingPaid($args),
                'admin.cancel_lesson' => $this->cancelLesson($actor, $args),
                'admin.refund_lesson' => $this->refundLesson($actor, $args),
                'admin.reschedule_lesson' => $this->rescheduleLesson($actor, $args),
                'admin.list_payments' => $this->listPayments($args),
                'admin.list_unmatched_transfers' => $this->listUnmatchedTransfers(),
                'admin.assign_transfer' => $this->assignTransfer($args),
                'admin.reject_transfer' => $this->rejectTransfer($args),
                'admin.trigger_import_transfers' => $this->triggerImport(),
                'admin.search_users' => $this->searchUsers($args),
                'admin.get_user' => $this->getUser($args),
                'admin.notify_user' => $this->notifyUser($args),
                'admin.assign_series_instructor' => $this->assignSeriesInstructor($args),
                'admin.grant_host_role' => $this->grantHostRole($args),
                'admin.set_operational_emails' => $this->setOperationalEmails($args),
                default => ToolResult::failure(sprintf('Unknown admin tool: %s', $name)),
            };
        } catch (\InvalidArgumentException $e) {
            return ToolResult::failure($e->getMessage());
        }
    }

    /** @throws \InvalidArgumentException */
    private function todaySchedule(ToolArguments $args): ToolResult
    {
        $date = $args->has('date')
            ? new \DateTimeImmutable($args->requireString('date'))
            : new \DateTimeImmutable('today');
        $lessons = $this->todayLessonsQuery->forDate($date);
        $items = [];
        foreach ($lessons as $lesson) {
            $data = $this->presenter->lesson($lesson);
            $data['bookings_count'] = $lesson->getBookings()->count();
            $items[] = $data;
        }

        return ToolResult::success(sprintf('Zajęcia %s: %d.', $date->format('Y-m-d'), count($items)), [
            'date' => $date->format('Y-m-d'),
            'lessons' => $items,
        ]);
    }

    /** @throws \InvalidArgumentException */
    private function listLessons(ToolArguments $args): ToolResult
    {
        $week = $args->string('week') ?? new \DateTimeImmutable('today')->format('Y-m-d');
        $query = $args->string('query');
        $limit = $args->int('limit', 50) ?? 50;
        $includeCancelled = $args->bool('include_cancelled');

        $lessons = $this->lessonRepository->findByFilters($query, null, $week, $limit);
        if ($includeCancelled) {
            // findByFilters only returns active; load cancelled in the same week window separately
            $weekStart = new \DateTimeImmutable($week);
            $weekEnd = $weekStart->modify('+7 days 23:59:59');
            $cancelled = $this->lessonQueries->findCancelledInRange($weekStart, $weekEnd);
            $lessons = array_merge($lessons, $cancelled);
        }

        $items = array_map($this->presenter->lesson(...), $lessons);

        return ToolResult::success(sprintf('Lekcje w tygodniu od %s: %d.', $week, count($items)), [
            'week' => $week,
            'lessons' => $items,
        ]);
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     */
    private function getLesson(ToolArguments $args): ToolResult
    {
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($lesson === null) {
            return ToolResult::failure('Lesson not found');
        }
        $data = $this->presenter->lesson($lesson);
        $attendees = [];
        foreach ($lesson->getBookings() as $booking) {
            if (in_array($booking->getStatus(), [Booking::STATUS_CANCELLED], true)) {
                continue;
            }
            $attendees[] = [
                'booking_id' => (string) $booking->getId(),
                'user' => $booking->getUser()->getName(),
                'email' => $booking->getUser()->getEmail(),
                'status' => $booking->getStatus(),
                'payment_status' => $booking->getPayment()?->getStatus(),
            ];
        }

        return ToolResult::success(sprintf('%s — %d uczestników.', $data['title'], count($attendees)), [
            ...$data,
            'waitlist_enabled' => $lesson->getWaitlistEnabled(),
            'attendees' => $attendees,
        ]);
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     */
    private function toggleLesson(ToolArguments $args): ToolResult
    {
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($lesson === null) {
            return ToolResult::failure('Lesson not found');
        }
        ($this->toggleLessonCancellation)($lesson);
        $this->entityManager->flush();

        return ToolResult::success(
            sprintf('Status lekcji ustawiony na %s.', $lesson->status),
            $this->presenter->lesson($lesson),
        );
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \DomainException
     */
    private function updateCapacity(ToolArguments $args): ToolResult
    {
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($lesson === null) {
            return ToolResult::failure('Lesson not found');
        }
        $capacity = $args->requireInt('capacity');
        if ($capacity < 1) {
            return ToolResult::failure('Capacity must be >= 1');
        }
        $lesson->setMetadata($lesson->getMetadata()->withCapacity($capacity));
        $this->entityManager->flush();

        return ToolResult::success(
            sprintf('Ustawiono pojemność na %d (wolne: %d).', $capacity, $lesson->getAvailableSpots()),
            $this->presenter->lesson($lesson),
        );
    }

    /**
     * @throws \InvalidArgumentException on a malformed lesson_id — caught in {@see call()}
     */
    private function setLessonWaitlist(ToolArguments $args): ToolResult
    {
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($lesson === null) {
            return ToolResult::failure('Lesson not found');
        }

        $mode = $args->requireString('mode');
        if (!in_array($mode, ['on', 'off', 'inherit'], true)) {
            return ToolResult::failure('mode must be on, off or inherit');
        }
        $lesson->setWaitlistEnabled(match ($mode) {
            'on' => true,
            'off' => false,
            default => null,
        });
        $this->entityManager->flush();

        return ToolResult::success(sprintf('Waitlist dla lekcji: %s.', $mode), $this->presenter->lesson($lesson));
    }

    /** @throws \InvalidArgumentException */
    private function listBookings(ToolArguments $args): ToolResult
    {
        $bookings = $this->bookingRepository->findFiltered(
            $args->string('status'),
            $args->string('query'),
            $args->int('limit', 30) ?? 30,
        );
        $items = array_map($this->presenter->booking(...), $bookings);

        return ToolResult::success(sprintf('Rezerwacje: %d.', count($items)), [
            'bookings' => $items,
        ]);
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Random\RandomException
     */
    private function createBooking(ToolArguments $args): ToolResult
    {
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($lesson === null) {
            return ToolResult::failure('Lesson not found');
        }

        // Throws \InvalidArgumentException (caught in call()) when the lesson has no such ticket option.
        $ticketOption = $lesson->getMatchingTicketOption($args->requireString('ticket_type'));

        $paymentMode = $args->requireString('payment');
        if (!in_array($paymentMode, ['paid', 'send_code', 'on_site'], true)) {
            return ToolResult::failure('payment must be one of: paid, send_code, on_site');
        }

        $email = strtolower(trim($args->requireString('email')));
        $user = $this->userRepository->findOneBy([
            'email' => $email,
        ]);
        if (!$user instanceof User) {
            $user = new User($email, $args->string('name') ?? $email);
            $this->entityManager->persist($user);
        }

        $price = $ticketOption->price;
        if ($args->has('price_override')) {
            try {
                $price = Money::of($args->requireString('price_override'), $price->getCurrency()->getCurrencyCode());
            } catch (MoneyException|MathException $e) {
                return ToolResult::failure('Invalid price_override: ' . $e->getMessage());
            }
        }

        $payment = new Payment(
            $user,
            $price,
            $paymentMode === 'on_site' ? PaymentMethod::PAY_ON_PLACE : PaymentMethod::ONLINE,
        );
        $this->entityManager->persist($payment);

        // BookingFactory handles the one_time / carnet_4 lesson split and keeps
        // Payment's inverse bookings collection in sync (needed by
        // BookingConfirmationSubscriber when we apply the pay transition below).
        $booking = $this->bookingFactory->createFrom($lesson, $ticketOption, $user, $payment);
        if ($args->has('notes')) {
            $booking->setNotes($args->requireString('notes'));
        }
        $this->entityManager->persist($booking);

        $summary = $this->applyBookingPaymentMode($paymentMode, $booking, $payment, $price, $email);

        $this->entityManager->flush();

        return ToolResult::success($summary, $this->presenter->booking($booking));
    }

    /**
     * Applies the admin-chosen payment mode to a freshly built (pending) booking
     * and its payment, and returns the Polish summary line for the chat reply.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Random\RandomException
     */
    private function applyBookingPaymentMode(
        string $mode,
        Booking $booking,
        Payment $payment,
        Money $price,
        string $email,
    ): string {
        if ($mode === 'paid') {
            if ($this->paymentStateMachine->can($payment, Payment::TRANSITION_PAY)) {
                $this->paymentStateMachine->apply($payment, Payment::TRANSITION_PAY);
            } else {
                $payment->setStatus(Payment::STATUS_PAID);
            }
            if ($booking->getStatus() === Booking::STATUS_PENDING) {
                $booking->setStatus(Booking::STATUS_ACTIVE);
            }

            return sprintf('Utworzono opłaconą, aktywną rezerwację dla %s.', $email);
        }

        if ($mode === 'on_site') {
            $booking->setStatus(Booking::STATUS_ACTIVE);

            return sprintf(
                'Utworzono aktywną rezerwację dla %s — płatność na miejscu (%s %s, status płatności: oczekująca).',
                $email,
                (string) $price->getAmount()->toFloat(),
                $price->getCurrency()->getCurrencyCode(),
            );
        }

        // send_code — pending booking + payment code, like the parent flow.
        new PaymentCode($payment, $this->paymentCodeGenerator->generateAvailable());

        return sprintf(
            'Utworzono rezerwację dla %s ze statusem "oczekująca". Przekaż instrukcję płatności BLIK z pola '
            . 'payment.instruction_pl; rezerwacja anuluje się automatycznie, jeśli nie zostanie opłacona w ciągu 30 minut (przelew na konto musi być ekspresowy).',
            $email,
        );
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Money\Exception\ContextException
     */
    private function markBookingPaid(ToolArguments $args): ToolResult
    {
        $booking = $this->bookingRepository->find(Ulid::fromString($args->requireString('booking_id')));
        if ($booking === null) {
            return ToolResult::failure('Booking not found');
        }
        $payment = $booking->getPayment();
        if ($payment === null) {
            $payment = new Payment($booking->getUser(), Money::of(0, 'PLN'));
            $booking->payment = $payment;
            $this->entityManager->persist($payment);
        }
        $this->markPaymentPaid($payment);
        if ($booking->getStatus() === Booking::STATUS_PENDING) {
            $booking->setStatus(Booking::STATUS_ACTIVE);
        }
        $this->entityManager->flush();

        return ToolResult::success('Płatność oznaczona jako opłacona.', $this->presenter->booking($booking));
    }

    /** @throws \InvalidArgumentException */
    private function markPaymentPaid(Payment $payment): void
    {
        if ($this->paymentStateMachine->can($payment, Payment::TRANSITION_PAY)) {
            $this->paymentStateMachine->apply($payment, Payment::TRANSITION_PAY);

            return;
        }

        $payment->setStatus(Payment::STATUS_PAID);
    }

    /**
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function cancelLesson(ChatActor $actor, ToolArguments $args): ToolResult
    {
        $booking = $this->bookingRepository->find(Ulid::fromString($args->requireString('booking_id')));
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($booking === null || $lesson === null) {
            return ToolResult::failure('Booking or lesson not found');
        }
        $this->bus->dispatch(
            new CancelLessonBooking(
                $booking->getId(),
                $lesson->getId(),
                $actor->requireUser(),
                $args->string('reason'),
            ),
        );

        return ToolResult::success('Lekcja odwołana (admin).');
    }

    /**
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function refundLesson(ChatActor $actor, ToolArguments $args): ToolResult
    {
        $booking = $this->bookingRepository->find(Ulid::fromString($args->requireString('booking_id')));
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        if ($booking === null || $lesson === null) {
            return ToolResult::failure('Booking or lesson not found');
        }
        $this->bus->dispatch(
            new RefundLessonBooking(
                $booking->getId(),
                $lesson->getId(),
                $actor->requireUser(),
                $args->string('reason'),
            ),
        );

        return ToolResult::success('Zwrot zlecony (admin).');
    }

    /**
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function rescheduleLesson(ChatActor $actor, ToolArguments $args): ToolResult
    {
        $booking = $this->bookingRepository->find(Ulid::fromString($args->requireString('booking_id')));
        $lesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('lesson_id')));
        $newLesson = $this->lessonRepository->find(Ulid::fromString($args->requireString('new_lesson_id')));
        if ($booking === null || $lesson === null || $newLesson === null) {
            return ToolResult::failure('Booking or lesson not found');
        }
        if ($booking->getLessons()->contains($newLesson)) {
            return ToolResult::failure('Selected lesson is already part of this booking');
        }
        $this->bus->dispatch(
            new RescheduleLessonBooking(
                $booking->getId(),
                $lesson->getId(),
                $newLesson->getId(),
                $actor->requireUser(),
                $args->string('reason'),
            ),
        );

        return ToolResult::success('Lekcja przełożona (admin).');
    }

    /** @throws \InvalidArgumentException */
    private function listPayments(ToolArguments $args): ToolResult
    {
        $search = $args->string('search') ?? '';
        $payments = $this->paymentRepository->findPendingWithSearch($search);
        $items = array_map($this->presenter->payment(...), $payments);

        return ToolResult::success(sprintf('Oczekujące płatności: %d.', count($items)), [
            'payments' => $items,
        ]);
    }

    private function listUnmatchedTransfers(): ToolResult
    {
        $transfers = $this->transferRepository->findBy([
            'payment' => null,
        ], [
            'transferredAt' => 'DESC',
        ]);
        $items = [];
        foreach ($transfers as $transfer) {
            $items[] = [
                'id' => $transfer->getId(),
                'sender' => $transfer->getSender(),
                'title' => $transfer->title,
                'amount' => $transfer->amount,
                'transferred_at' => $transfer->getTransferredAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        return ToolResult::success(sprintf('Nieprzypisane przelewy: %d.', count($items)), [
            'transfers' => $items,
        ]);
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     */
    private function assignTransfer(ToolArguments $args): ToolResult
    {
        $transfer = $this->transferRepository->find($args->requireInt('transfer_id'));
        $payment = $this->paymentRepository->find(Ulid::fromString($args->requireString('payment_id')));
        if ($transfer === null || $payment === null) {
            return ToolResult::failure('Transfer or payment not found');
        }
        $transfer->setPayment($payment);
        if ($this->paymentStateMachine->can($payment, Payment::TRANSITION_PAY)) {
            $this->paymentStateMachine->apply($payment, Payment::TRANSITION_PAY);
        }
        $this->entityManager->flush();

        return ToolResult::success('Przelew przypisany do płatności.', [
            'transfer_id' => $transfer->getId(),
            'payment' => $this->presenter->payment($payment),
        ]);
    }

    /** @throws \InvalidArgumentException */
    private function rejectTransfer(ToolArguments $args): ToolResult
    {
        $transfer = $this->transferRepository->find($args->requireInt('transfer_id'));
        if ($transfer === null) {
            return ToolResult::failure('Transfer not found');
        }
        $this->entityManager->remove($transfer);
        $this->entityManager->flush();

        return ToolResult::success('Przelew odrzucony/usunięty.');
    }

    /** @throws \Symfony\Component\Messenger\Exception\ExceptionInterface */
    private function triggerImport(): ToolResult
    {
        $this->bus->dispatch(new ImportTransfersFromMail());

        return ToolResult::success('Uruchomiono import przelewów z poczty.');
    }

    /** @throws \InvalidArgumentException */
    private function searchUsers(ToolArguments $args): ToolResult
    {
        $users = $this->userRepository->findAllMatching($args->requireString('query'));
        $items = array_map($this->presenter->userSummary(...), $users);

        return ToolResult::success(sprintf('Użytkownicy: %d.', count($items)), [
            'users' => $items,
        ]);
    }

    /** @throws \InvalidArgumentException */
    private function getUser(ToolArguments $args): ToolResult
    {
        $user = null;
        if ($args->has('user_id')) {
            $user = $this->userRepository->find($args->requireInt('user_id'));
        } elseif ($args->has('email')) {
            $user = $this->userRepository->findOneBy([
                'email' => strtolower($args->requireString('email')),
            ]);
        }
        if (!$user instanceof User) {
            return ToolResult::failure('User not found');
        }
        $data = $this->presenter->userSummary($user);
        $data['bookings'] = [];
        foreach ($user->getBookings() as $booking) {
            $data['bookings'][] = $this->presenter->booking($booking);
        }
        $data['children'] = [];
        foreach ($user->getChildren() as $child) {
            $data['children'][] = [
                'id' => (string) $child->getId(),
                'name' => $child->getName(),
                'birthday' => $child->getBirthday()?->format('Y-m-d'),
            ];
        }

        return ToolResult::success(
            sprintf('%s <%s>, rezerwacji: %d.', $user->getName(), $user->getEmail(), count($data['bookings'])),
            $data,
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function listSeries(ToolArguments $args): ToolResult
    {
        $week = $args->string('week') ?? new \DateTimeImmutable('today')->format('Y-m-d');
        $start = new \DateTimeImmutable($week);
        $end = $start->modify('+7 days 23:59:59');
        $seriesList = $this->seriesRepository->findInRange($start, $end, $args->bool('include_cancelled'));
        $items = [];
        foreach ($seriesList as $series) {
            $first = $series->lessons->isEmpty() ? null : $series->getFirstLesson();
            $items[] = [
                'id' => (string) $series->getId(),
                'status' => $series->status,
                'type' => $series->type->value,
                'lessons_count' => $series->lessons->count(),
                'title' => $first?->getMetadata()->title,
                'ticket_options' => array_map($this->presenter->ticketOption(...), $series->ticketOptions),
            ];
        }

        return ToolResult::success(sprintf('Serie w tygodniu od %s: %d.', $week, count($items)), [
            'week' => $week,
            'series' => $items,
        ]);
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     * @throws \InvalidArgumentException
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Money\Exception\ContextException
     */
    private function updateSeries(ToolArguments $args): ToolResult
    {
        $series = $this->seriesRepository->find(Ulid::fromString($args->requireString('series_id')));
        if (!$series instanceof Series) {
            return ToolResult::failure('Series not found');
        }
        $ticketOptionsInput = $args->array('ticket_options');
        if ($ticketOptionsInput !== null) {
            $ticketOptions = [];
            foreach (array_keys($ticketOptionsInput) as $index) {
                /** @var mixed $row */
                $row = $ticketOptionsInput[$index];
                if (!is_array($row)) {
                    return ToolResult::failure('Each ticket_options item must be an object');
                }
                /** @var mixed $typeRaw */
                $typeRaw = $row['type'] ?? null;
                /** @var mixed $amountRaw */
                $amountRaw = $row['amount'] ?? '0.00';
                /** @var mixed $currencyRaw */
                $currencyRaw = $row['currency'] ?? 'PLN';
                /** @var mixed $descriptionRaw */
                $descriptionRaw = $row['description'] ?? '';
                /** @var mixed $policyRaw */
                $policyRaw = $row['reschedule_policy'] ?? TicketReschedulePolicy::ONETIME_24H_BEFORE->value;
                if (!is_string($typeRaw) && !is_int($typeRaw)) {
                    return ToolResult::failure('ticket_options.type must be a string');
                }
                $type = TicketType::from((string) $typeRaw);
                $amount = is_string($amountRaw) || is_int($amountRaw) || is_float($amountRaw)
                    ? (string) $amountRaw
                    : '0.00';
                $currency = is_string($currencyRaw) ? $currencyRaw : 'PLN';
                $description = is_string($descriptionRaw) ? $descriptionRaw : '';
                $policyValue = is_string($policyRaw) ? $policyRaw : TicketReschedulePolicy::ONETIME_24H_BEFORE->value;
                $ticketOptions[] = new TicketOption(
                    $type,
                    Money::of($amount, $currency !== '' ? $currency : 'PLN'),
                    $description,
                    TicketReschedulePolicy::from($policyValue),
                );
            }
            $series->ticketOptions = $ticketOptions;
        }

        $this->entityManager->flush();

        return ToolResult::success(
            sprintf('Seria %s zaktualizowana (status: %s).', (string) $series->getId(), $series->status),
            [
                'id' => (string) $series->getId(),
                'status' => $series->status,
                'ticket_options' => array_map($this->presenter->ticketOption(...), $series->ticketOptions),
            ],
        );
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     * @throws \DomainException
     */
    private function cloneTemplateLesson(ToolArguments $args): ToolResult
    {
        $templateId = $args->requireString('template_lesson_id');
        if (!Ulid::isValid(trim($templateId))) {
            return ToolResult::failure(
                'Invalid template_lesson_id ULID. To list workshops use user.list_upcoming_lessons. To create a lesson use admin.clone_template_lesson with a real ULID.',
                'Niepoprawny ULID szablonu. Lista zajęć: user.list_upcoming_lessons. Tworzenie: admin.clone_template_lesson z prawdziwym ULID.',
            );
        }

        $template = $this->lessonRepository->find(Ulid::fromString($templateId));
        if ($template === null) {
            return ToolResult::failure('Template lesson not found');
        }
        $schedule = new \DateTimeImmutable($args->requireString('schedule'));
        $metadata = $template->getMetadata();
        $capacity = $args->int('capacity');
        if ($capacity !== null) {
            $metadata = $metadata->withCapacity($capacity);
        }
        $lesson = new Lesson($metadata, $schedule);
        $series = $template->getSeries();
        if ($series !== null) {
            $lesson->setSeries($series);
        }
        $this->entityManager->persist($lesson);
        $this->entityManager->flush();

        return ToolResult::success(
            sprintf('Utworzono lekcję %s na %s.', $metadata->title, $schedule->format('Y-m-d H:i')),
            $this->presenter->lesson($lesson),
        );
    }

    /**
     * @throws \ValueError
     * @throws \InvalidArgumentException
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     */
    private function notifyUser(ToolArguments $args): ToolResult
    {
        $user = $this->resolveUser($args);
        if (!$user instanceof User) {
            return ToolResult::failure('User not found (provide user_id or email)');
        }

        $severity = NotificationSeverity::Info;
        if ($args->has('severity')) {
            $severity = NotificationSeverity::from($args->requireString('severity'));
        }

        $notification = $this->inAppNotificationService->notify(
            $user,
            $args->requireString('title'),
            $args->string('body'),
            $args->string('url'),
            $severity,
        );

        return ToolResult::success(sprintf('Wysłano powiadomienie do %s.', $user->getEmail()), [
            'notification_id' => (string) $notification->getId(),
            'user_id' => $user->getId(),
        ]);
    }

    /** @throws \InvalidArgumentException */
    private function assignSeriesInstructor(ToolArguments $args): ToolResult
    {
        try {
            $series = $this->seriesRepository->find(Ulid::fromString($args->requireString('series_id')));
        } catch (\InvalidArgumentException) {
            $series = null;
        }
        if (!$series instanceof Series) {
            return ToolResult::failure('Series not found');
        }
        $user = $this->resolveUser($args);
        if (!$user instanceof User) {
            return ToolResult::failure('User not found (provide user_id or email)');
        }

        $alreadyInstructor = $series->getInstructors()->contains($user);
        if (!$alreadyInstructor) {
            $series->addInstructor($user);
            $this->entityManager->flush();
        }

        return ToolResult::success(
            $alreadyInstructor
                ? sprintf('%s już prowadzi serię %s.', $user->getEmail(), (string) $series->getId())
                : sprintf('%s przypisano jako prowadzącego serię %s.', $user->getEmail(), (string) $series->getId()),
            [
                'series_id' => (string) $series->getId(),
                'user_id' => $user->getId(),
                'already_instructor' => $alreadyInstructor,
                'has_host_role' => $user->hasRole('ROLE_HOST'),
            ],
        );
    }

    /** @throws \InvalidArgumentException */
    private function grantHostRole(ToolArguments $args): ToolResult
    {
        $user = $this->resolveUser($args);
        if (!$user instanceof User) {
            return ToolResult::failure('User not found (provide user_id or email)');
        }

        $alreadyHost = $user->hasRole('ROLE_HOST');
        if (!$alreadyHost) {
            $user->setRoles([...$user->getRoles(), 'ROLE_HOST']);
            $this->entityManager->flush();
        }

        return ToolResult::success(
            $alreadyHost
                ? sprintf('%s ma już rolę ROLE_HOST.', $user->getEmail())
                : sprintf('Nadano rolę ROLE_HOST użytkownikowi %s.', $user->getEmail()),
            [
                'user_id' => $user->getId(),
                'already_host' => $alreadyHost,
                'roles' => $user->getRoles(),
            ],
        );
    }

    /** @throws \InvalidArgumentException */
    private function setOperationalEmails(ToolArguments $args): ToolResult
    {
        $user = $this->resolveUser($args);
        if (!$user instanceof User) {
            return ToolResult::failure('User not found (provide user_id or email)');
        }

        $enabled = $args->bool('enabled');
        $user->setOperationalEmails($enabled);
        $this->entityManager->flush();

        return ToolResult::success(
            $enabled
                ? sprintf('%s otrzymuje e-maile operacyjne.', $user->getEmail())
                : sprintf('%s nie będzie otrzymywać e-maili operacyjnych.', $user->getEmail()),
            [
                'user_id' => $user->getId(),
                'operational_emails' => $enabled,
            ],
        );
    }

    /** @throws \InvalidArgumentException */
    private function resolveUser(ToolArguments $args): ?User
    {
        if ($args->has('user_id')) {
            return $this->userRepository->find($args->requireInt('user_id'));
        }
        if ($args->has('email')) {
            return $this->userRepository->findOneBy([
                'email' => strtolower($args->requireString('email')),
            ]);
        }

        return null;
    }
}
