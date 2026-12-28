<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Component;

use App\Application\Command\Notification\SendBookingCancellationNotificationCommand;
use App\Entity\Booking;
use App\Entity\Lesson;
use App\Entity\User;
use App\Tests\Assembler\BookingAssembler;
use App\Tests\Assembler\LessonAssembler;
use App\Tests\Assembler\UserAssembler;
use App\UserInterface\Http\Component\UpcomingAttendeesComponent;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Zenstruck\Messenger\Test\InteractsWithMessenger;

/**
 * The "cancel" admin action must behave like every other cancellation entry
 * point, i.e. go through CancelBookingOccurrence rather than the entity.
 */
#[Group('functional')]
final class UpcomingAttendeesAdminCancelTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use InteractsWithMessenger;

    private EntityManagerInterface $entityManager;

    private KernelBrowser $client;

    private User $admin;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        static::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $this->admin = UserAssembler::new()->withRoles('ROLE_ADMIN')->assemble();
        $this->entityManager->persist($this->admin);
    }

    public function testCancellingTheLastActiveLessonCancelsTheWholeBooking(): void
    {
        $lesson = $this->lesson('+1 day');
        $booking = $this->booking(Booking::STATUS_ACTIVE, $lesson);

        $component = $this->executeAdminCancel($booking, $lesson);

        static::assertNull($component->errorMessage);
        static::assertSame('Booking cancelled successfully', $component->successMessage);

        $reloaded = $this->reloadBooking($booking);
        static::assertTrue($reloaded->isLessonCancelled($lesson));
        static::assertSame(Booking::STATUS_CANCELLED, $reloaded->getStatus());
        static::assertSame(
            $this->admin->getId(),
            $reloaded->getLessonsMap()->getCancelledByUserId($lesson->getId()),
            'cancellation should record the admin who cancelled it',
        );

        // The booking-level "cancel" transition fired, so the customer gets notified.
        $this->transport('async')->queue()->assertContains(SendBookingCancellationNotificationCommand::class, 1);
    }

    public function testCancellingOneOfSeveralLessonsKeepsTheBookingActive(): void
    {
        $cancelledLesson = $this->lesson('+1 day');
        $remainingLesson = $this->lesson('+8 days');
        $booking = $this->booking(Booking::STATUS_ACTIVE, $cancelledLesson, $remainingLesson);

        $component = $this->executeAdminCancel($booking, $cancelledLesson);

        static::assertNull($component->errorMessage);
        static::assertSame('Booking cancelled successfully', $component->successMessage);

        $reloaded = $this->reloadBooking($booking);
        static::assertTrue($reloaded->isLessonCancelled($cancelledLesson));
        static::assertFalse($reloaded->isLessonCancelled($remainingLesson));
        static::assertSame(Booking::STATUS_ACTIVE, $reloaded->getStatus());

        // The booking itself was not cancelled, so no cancellation email to the customer.
        $this->transport('async')->queue()->assertNotContains(SendBookingCancellationNotificationCommand::class);
    }

    public function testCancelThatIsNotAllowedReportsAnError(): void
    {
        $lesson = $this->lesson('+1 day');
        $booking = $this->booking(Booking::STATUS_PAST, $lesson);

        $component = $this->executeAdminCancel($booking, $lesson);

        static::assertNull($component->successMessage);
        static::assertSame('This lesson can no longer be cancelled', $component->errorMessage);

        $reloaded = $this->reloadBooking($booking);
        static::assertFalse($reloaded->isLessonCancelled($lesson));
        static::assertSame(Booking::STATUS_PAST, $reloaded->getStatus());
    }

    private function lesson(string $when): Lesson
    {
        $lesson = LessonAssembler::new()->withSchedule(Clock::get()->now()->modify($when))->assemble();
        $this->entityManager->persist($lesson);

        return $lesson;
    }

    private function booking(string $status, Lesson ...$lessons): Booking
    {
        $customer = UserAssembler::new()->assemble();
        $booking = BookingAssembler::new()
            ->withUser($customer)
            ->withLessons(...$lessons)
            ->withStatus($status)
            ->assemble();

        $this->entityManager->persist($customer);
        $this->entityManager->persist($booking);
        $this->entityManager->flush();

        return $booking;
    }

    private function executeAdminCancel(Booking $booking, Lesson $lesson): UpcomingAttendeesComponent
    {
        $this->client->loginUser($this->admin);

        $testComponent = $this->createLiveComponent(name: UpcomingAttendeesComponent::class, client: $this->client);
        $testComponent->set('adminModalBookingId', (string) $booking->getId());
        $testComponent->set('adminModalLessonId', (string) $lesson->getId());
        $testComponent->set('adminAction', 'cancel');
        $testComponent->call('executeAdminAction');

        $component = $testComponent->component();
        static::assertInstanceOf(UpcomingAttendeesComponent::class, $component);

        return $component;
    }

    private function reloadBooking(Booking $booking): Booking
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->getRepository(Booking::class)->find($booking->getId());
        static::assertInstanceOf(Booking::class, $reloaded);

        return $reloaded;
    }
}
