<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Component;

use App\Application\Service\ActivityLogger;
use App\Application\Service\Payment\PaymentCodeGenerator;
use App\Application\Workflow\StateMachinesInterface;
use App\Entity\ActivityType;
use App\Entity\Booking;
use App\Entity\Child;
use App\Entity\Lesson;
use App\Entity\Payment;
use App\Entity\User;
use App\Infrastructure\Doctrine\Repository\BookingRepository;
use App\Infrastructure\Doctrine\Repository\ChildRepository;
use App\Infrastructure\Doctrine\Repository\LessonRepository;
use App\Infrastructure\Doctrine\Repository\UserRepository;
use App\Message\CancelLessonBooking;
use Brick\Money\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
final class UpcomingAttendeesComponent extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp(writable: true, url: true)]
    public string $week;

    // Fast booking modal state/fields
    #[LiveProp(writable: true)]
    public bool $modalOpened = false;

    #[LiveProp(writable: true)]
    public ?string $selectedLessonId = null;

    // Autocomplete for existing users
    #[LiveProp(writable: true)]
    public ?string $userSearch = null;

    #[LiveProp(writable: true)]
    public ?string $selectedUserId = null;

    #[LiveProp(writable: true)]
    public ?string $selectedChildId = null;

    #[LiveProp(writable: true)]
    public string $customerEmail = '';

    #[LiveProp(writable: true)]
    public string $customerName = '';

    #[LiveProp(writable: true)]
    public string $notes = '';

    #[LiveProp]
    public ?string $errorMessage = null;

    #[LiveProp]
    public ?string $successMessage = null;

    // Actions dropdown state
    #[LiveProp(writable: true)]
    public ?string $actionsForBookingId = null;

    // Payment modal for booking payments
    #[LiveProp(writable: true)]
    public bool $paymentModalOpened = false;

    #[LiveProp]
    public ?string $paymentCode = null;

    public ?Money $paymentAmount = null;

    // Admin actions modal state
    #[LiveProp(writable: true)]
    public bool $adminModalOpened = false;

    #[LiveProp(writable: true)]
    public ?string $adminModalBookingId = null;

    #[LiveProp(writable: true)]
    public ?string $adminModalLessonId = null;

    #[LiveProp(writable: true)]
    public ?string $adminNote = null;

    #[LiveProp(writable: true)]
    public ?string $adminAction = null;

    #[LiveProp(writable: true)]
    public ?string $rescheduleDate = null;

    #[LiveProp(writable: true)]
    public ?string $rescheduleTime = null;

    public function __construct(
        private readonly LessonRepository $lessonRepository,
        private readonly UserRepository $userRepository,
        private readonly BookingRepository $bookingRepository,
        private readonly ChildRepository $childRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActivityLogger $activityLogger,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly PaymentCodeGenerator $paymentCodeGenerator,
        private readonly StateMachinesInterface $stateMachines,
        private readonly MessageBusInterface $messageBus,
    ) {
        $this->week = Clock::get()->now()->format('Y-m-d');
        $this->adminAction = '';
    }

    /**
     * @return Lesson[]
     */
    public function getLessons(): array
    {
        $startDate = new \DateTimeImmutable($this->week);
        $endDate = $startDate->modify('+7 days');

        // Always fetch cancelled lessons/bookings too; the template groups them
        // into the shared "inactive reservations" disclosure.
        return $this->lessonRepository->findUpcomingWithBookingsInRange($startDate, $endDate, true);
    }

    /**
     * @return array{carnets: Booking[], single: Booking[], inactive: Booking[]}
     */
    public function getGroupedBookings(Lesson $lesson): array
    {
        $carnets = [];
        $single = [];
        $inactive = [];

        foreach ($lesson->getBookings() as $booking) {
            // Cancelled bookings — and bookings whose seat on *this* lesson was
            // cancelled or rescheduled away — go into the inactive group;
            // pending holds a seat and stays with the active attendees.
            if (
                !$booking->occupiesSeat()
                || $booking->isLessonCancelled($lesson)
                || $booking->isLessonRescheduled($lesson)
            ) {
                $inactive[] = $booking;
                continue;
            }

            if ($booking->isCarnet()) {
                $carnets[] = $booking;
            } else {
                $single[] = $booking;
            }
        }

        return [
            'carnets' => $carnets,
            'single' => $single,
            'inactive' => $inactive,
        ];
    }

    public function getWeekEnd(): \DateTimeImmutable
    {
        return $this->getWeekStart()->modify('+7 days');
    }

    public function getWeekStart(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->week);
    }

    /** @throws \Symfony\Component\Uid\Exception\InvalidArgumentException */
    #[LiveAction]
    public function increaseCapacity(#[LiveArg] string $lessonId): void
    {
        // Convert incoming ULID string to Ulid object to ensure proper DBAL binding
        $id = Ulid::fromString($lessonId);
        $lesson = $this->lessonRepository->find($id);
        if ($lesson) {
            $lesson->getMetadata()->capacity++;
            $this->entityManager->flush();
        }
    }

    /** @throws \Symfony\Component\Uid\Exception\InvalidArgumentException */
    #[LiveAction]
    public function decreaseCapacity(#[LiveArg] string $lessonId): void
    {
        $id = Ulid::fromString($lessonId);
        $lesson = $this->lessonRepository->find($id);
        if ($lesson && $lesson->getAvailableSpots() > 0) {
            $lesson->getMetadata()->capacity--;
            $this->entityManager->flush();
        }
    }

    #[LiveAction]
    public function openActions(#[LiveArg] string $bookingId): void
    {
        $this->actionsForBookingId = $this->actionsForBookingId === $bookingId ? null : $bookingId;
    }

    #[LiveAction]
    public function closeActions(): void
    {
        $this->actionsForBookingId = null;
    }

    /** @throws \Symfony\Component\Uid\Exception\InvalidArgumentException */
    #[LiveAction]
    public function openAdminModal(#[LiveArg] string $bookingId, #[LiveArg] string $lessonId): void
    {
        $this->adminModalBookingId = $bookingId;
        $this->adminModalLessonId = $lessonId;
        $this->adminModalOpened = true;

        // Preload existing note if any
        $booking = $this->bookingRepository->find(Ulid::fromString($bookingId));
        if ($booking instanceof Booking) {
            $this->adminNote = $booking->getNotes() ?? '';
        } else {
            $this->adminNote = null;
        }
    }

    #[LiveAction]
    public function closeAdminModal(): void
    {
        $this->adminModalOpened = false;
        $this->adminModalBookingId = null;
        $this->adminModalLessonId = null;
        $this->adminNote = null;
        $this->adminAction = null;
        $this->rescheduleDate = null;
        $this->rescheduleTime = null;
    }

    #[LiveAction]
    public function openAdminActions(string $bookingId, string $lessonId): void
    {
        $this->adminModalOpened = true;
        $this->adminModalBookingId = $bookingId;
        $this->adminModalLessonId = $lessonId;
        $this->adminAction = null;
        $this->adminNote = null;
        $this->errorMessage = null;
        $this->successMessage = null;
    }

    #[LiveAction]
    public function setAdminAction(string $action): void
    {
        $this->adminAction = $action;
        $this->errorMessage = null;
        $this->successMessage = null;

        if ($action === 'reschedule' && !$this->rescheduleDate) {
            $this->rescheduleDate = new \DateTime()->format('Y-m-d');
            $this->rescheduleTime = '18:00';
        }
    }

    /** @throws \Symfony\Component\Messenger\Exception\ExceptionInterface */
    #[LiveAction]
    public function executeAdminAction(): void
    {
        try {
            $booking = $this->bookingRepository->find($this->adminModalBookingId);
            $currentLesson = $this->lessonRepository->find($this->adminModalLessonId);

            if (!$booking || !$currentLesson) {
                throw new \RuntimeException('Booking or lesson not found');
            }

            switch ($this->adminAction) {
                case 'add_note':
                    $booking->setNotes($this->adminNote);
                    $this->entityManager->flush();
                    $this->successMessage = 'Note added successfully';
                    break;

                case 'cancel':
                    $this->cancelBookedLesson($booking, $currentLesson);
                    $this->successMessage = 'Booking cancelled successfully';
                    break;

                case 'mark_refund':
                    $payment = $booking->getPayment();
                    if ($payment !== null) {
                        $this->stateMachines->apply($payment, Payment::TRANSITION_REQUEST_REFUND);
                        $this->entityManager->flush();
                    } else {
                        throw new \RuntimeException('No payment found for this booking');
                    }
                    break;

                case 'reschedule':
                    if (!$this->rescheduleDate || !$this->rescheduleTime) {
                        throw new \RuntimeException('Please select a date and time');
                    }

                    $newDateTime = \DateTime::createFromFormat(
                        'Y-m-d H:i',
                        $this->rescheduleDate . ' ' . $this->rescheduleTime,
                    );

                    throw new \RuntimeException('Invalid date or time format');

                default:
                    throw new \RuntimeException('Invalid action');
            }
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    /** @throws \Symfony\Component\Uid\Exception\InvalidArgumentException */
    #[LiveAction]
    public function saveBookingNote(#[LiveArg] string $bookingId): void
    {
        $booking = $this->bookingRepository->find(Ulid::fromString($bookingId));
        if (!$booking instanceof Booking) {
            return;
        }
        $booking->setNotes($this->adminNote);
        $this->entityManager->flush();
    }

    /**
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \OutOfBoundsException
     */
    #[LiveAction]
    public function markToRefund(#[LiveArg] string $bookingId, #[LiveArg] string $lessonId): void
    {
        $booking = $this->bookingRepository->find(Ulid::fromString($bookingId));
        if (!$booking instanceof Booking) {
            return;
        }
        $booking->refundLesson($lessonId, 'Marked to refund by admin');
        $this->entityManager->flush();
    }

    #[LiveAction]
    public function openFastBooking(#[LiveArg] string $lessonId): void
    {
        $this->selectedLessonId = $lessonId;
        $this->modalOpened = true;
        $this->errorMessage = null;
        $this->successMessage = null;
    }

    #[LiveAction]
    public function closeModal(): void
    {
        $this->modalOpened = false;
        $this->selectedLessonId = null;
        $this->selectedUserId = null;
        $this->userSearch = null;
        $this->customerEmail = '';
        $this->customerName = '';
        $this->notes = '';
        $this->errorMessage = null;
        $this->successMessage = null;
    }

    /**
     * @return array<int, User>
     */
    public function getFilteredUsers(): array
    {
        if ($this->userSearch === null || strlen(trim($this->userSearch)) < 2) {
            return [];
        }
        $qb = $this->userRepository
            ->createQueryBuilder('u')
            ->where('u.name LIKE :q OR u.email LIKE :q')
            ->setParameter('q', '%' . trim($this->userSearch) . '%')
            ->orderBy('u.name', 'ASC')
            ->setMaxResults(10);
        /** @var list<User> */
        return $qb->getQuery()->getResult();
    }

    /**
     * @return array<int, Child>
     */
    public function getSelectedUserChildren(): array
    {
        if (!$this->selectedUserId) {
            return [];
        }

        $user = $this->userRepository->find((int) $this->selectedUserId);
        if (!$user instanceof User) {
            return [];
        }

        return $user->getChildren()->toArray();
    }

    #[LiveAction]
    public function selectExistingUser(#[LiveArg] int $userId): void
    {
        $user = $this->userRepository->find($userId);

        if (!$user instanceof User) {
            return;
        }
        $this->selectedUserId = (string) $user->getId();
        $this->selectedChildId = null;

        $this->customerEmail = $user->getEmail();
        $this->customerName = $user->getName();
        $this->userSearch = null;
        $this->errorMessage = null;
    }

    #[LiveAction]
    public function clearSelectedUser(): void
    {
        $this->selectedUserId = null;
        $this->selectedChildId = null;
        $this->userSearch = null;
        $this->customerEmail = '';
        $this->customerName = '';
    }

    /**
     * @throws \Symfony\Component\Routing\Exception\InvalidParameterException
     * @throws \Symfony\Component\Routing\Exception\MissingMandatoryParametersException
     * @throws \Symfony\Component\Routing\Exception\RouteNotFoundException
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \InvalidArgumentException
     */
    #[LiveAction]
    public function confirmFastBooking(): void
    {
        $this->errorMessage = null;
        $this->successMessage = null;

        if (!$this->selectedLessonId) {
            $this->errorMessage = 'Brak wybranych zajęć';
            return;
        }
        if ($this->customerEmail === '') {
            $this->errorMessage = 'Podaj e-mail uczestnika';
            return;
        }
        if ($this->customerName === '') {
            $this->errorMessage = 'Podaj imię i nazwisko uczestnika';
            return;
        }

        try {
            $lesson = $this->lessonRepository->find(Ulid::fromString($this->selectedLessonId));
        } catch (\Throwable) {
            $lesson = null;
        }
        if (!$lesson) {
            $this->errorMessage = 'Nie znaleziono zajęć';
            return;
        }
        if (!$lesson->canBeBooked()) {
            $this->errorMessage = 'Brak miejsc lub zajęcia nieaktywne';
            return;
        }

        $user = $this->findOrCreateBookingCustomer();

        // Create booking without payment and mark active immediately
        $booking = new Booking($user, null);
        $booking->addLesson($lesson);
        if ($this->notes !== '') {
            $booking->setNotes($this->notes);
        }

        if ($this->selectedChildId) {
            $child = $this->childRepository->find(Ulid::fromString($this->selectedChildId));
            if ($child instanceof Child && $child->getOwner()->getId() === $user->getId()) {
                $booking->setChild($child);
            }
        }

        $booking->setStatus(Booking::STATUS_ACTIVE);

        $this->entityManager->persist($booking);
        $this->entityManager->flush();

        $userId = $user->getId();
        $this->activityLogger->log(
            type: ActivityType::BOOKING_CREATED,
            title: sprintf('%s zarezerwował/a zajęcia (dodane przez admina)', $user->getName()),
            subject: $user,
            summary: $lesson->getMetadata()->title,
            url: $userId !== null
                ? $this->urlGenerator->generate('app_admin_user_view', [
                    'id' => $userId,
                ]) : null,
            context: [
                'bookingId' => (string) $booking->getId(),
            ],
        );

        $this->successMessage = 'Dodano rezerwację';
        // Reset form but keep modal open to show success
        $this->notes = '';
    }

    #[LiveAction]
    public function markPaid(#[LiveArg] string $bookingId): void
    {
        try {
            $booking = $this->bookingRepository->find(Ulid::fromString($bookingId));
            if (!$booking) {
                return;
            }
            if (!$booking->payment) {
                // Create zero-amount payment to mark as paid if none exists
                $payment = new Payment($booking->getUser(), Money::of(0, 'PLN'));
                $this->entityManager->persist($payment);
                $booking->payment = $payment;
            }
            $booking->payment->setStatus(Payment::STATUS_PAID);
            $this->entityManager->flush();

            $user = $booking->getUser();
            $userId = $user->getId();
            $this->activityLogger->log(
                type: ActivityType::PAYMENT_MARKED_PAID,
                title: sprintf('%s oznaczony/a jako opłacony/a przez admina', $user->getName()),
                subject: $user,
                url: $userId !== null
                    ? $this->urlGenerator->generate('app_admin_user_view', [
                        'id' => $userId,
                    ]) : null,
                context: [
                    'bookingId' => (string) $booking->getId(),
                ],
            );
        } catch (\Throwable) {
            // ignore
            return;
        }
    }

    #[LiveAction]
    public function markUnpaid(#[LiveArg] string $bookingId): void
    {
        try {
            $booking = $this->bookingRepository->find(Ulid::fromString($bookingId));
            if (!$booking || !$booking->payment) {
                return;
            }
            $booking->payment->setStatus(Payment::STATUS_PENDING);
            $this->entityManager->flush();
        } catch (\Throwable) {
            // ignore
            return;
        }
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \RuntimeException
     * @throws \Random\RandomException
     * @throws \Brick\Math\Exception\MathException
     */
    #[LiveAction]
    public function payForBooking(#[LiveArg] string $bookingId, #[LiveArg] string $lessonId): void
    {
        $this->paymentCode = null;
        $this->paymentAmount = null;
        try {
            $booking = $this->bookingRepository->find(Ulid::fromString($bookingId));
            $lesson = $this->lessonRepository->find(Ulid::fromString($lessonId));
        } catch (\Throwable) {
            $booking = null;
            $lesson = null;
        }
        if (!$booking || !$lesson) {
            return;
        }

        $payment = $this->ensureBookingPayment($booking, $lesson);

        // Ensure PaymentCode exists
        if (!$payment->getPaymentCode()) {
            $this->paymentCodeGenerator->createFor($payment);
        }

        $this->entityManager->flush();

        $this->paymentCode = $payment->getPaymentCode()?->getCode();
        $this->paymentAmount = $payment->getAmount();
        $this->paymentModalOpened = true;
        $this->actionsForBookingId = null;
    }

    /**
     * Goes through CancelLessonBooking (routed sync) rather than the entity, so
     * the booking-level transition, notifications and waitlist offers all happen.
     *
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     * @throws \LogicException
     * @throws \RuntimeException
     */
    private function cancelBookedLesson(Booking $booking, Lesson $lesson): void
    {
        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw new \RuntimeException('Unable to cancel lesson: not logged in as admin');
        }

        $this->messageBus->dispatch(
            new CancelLessonBooking($booking->getId(), $lesson->getId(), $admin, 'Cancelled by admin'),
        );

        // A cancel that isn't allowed is a logged no-op, not an exception. Re-fetch,
        // as the entity manager may have been reset while handling the message.
        $handledBooking = $this->bookingRepository->find($booking->getId());
        if ($handledBooking?->isLessonCancelled($lesson) !== true) {
            throw new \RuntimeException('This lesson can no longer be cancelled');
        }
    }

    /** @throws \InvalidArgumentException */
    private function findOrCreateBookingCustomer(): User
    {
        $user = $this->userRepository->findOneBy(['email' => $this->customerEmail]);
        if ($user instanceof User) {
            if ($user->getName() !== $this->customerName) {
                $user->setName($this->customerName);
            }

            return $user;
        }

        $user = new User($this->customerEmail, $this->customerName);
        $this->entityManager->persist($user);

        return $user;
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Money\Exception\ContextException
     */
    private function ensureBookingPayment(Booking $booking, Lesson $lesson): Payment
    {
        $amount = $lesson->defaultTicketOption()->price ?? Money::of(0, 'PLN');
        $payment = $booking->payment;

        if ($payment !== null && (string) $payment->getAmount()->getAmount() === (string) $amount->getAmount()) {
            return $payment;
        }

        $payment = new Payment($booking->getUser(), $amount);
        $this->entityManager->persist($payment);
        $booking->payment = $payment;

        return $payment;
    }

    #[LiveAction]
    public function closePaymentModal(): void
    {
        $this->paymentModalOpened = false;
        $this->paymentCode = null;
        $this->paymentAmount = null;
    }
}
