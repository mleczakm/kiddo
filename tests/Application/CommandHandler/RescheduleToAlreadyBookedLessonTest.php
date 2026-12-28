<?php

declare(strict_types=1);

namespace App\Tests\Application\CommandHandler;

use App\Entity\Booking;
use App\Entity\Lesson;
use App\Entity\User;
use App\Message\RescheduleLessonBooking;
use App\MessageHandler\RescheduleLessonBookingHandler;
use App\Tests\Assembler\BookingAssembler;
use App\Tests\Assembler\LessonAssembler;
use App\Tests\Assembler\UserAssembler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;

/**
 * Moving a lesson onto one the booking already has adds no active occurrence,
 * so accepting it could leave a confirmed booking without any active lesson.
 */
#[Group('functional')]
final class RescheduleToAlreadyBookedLessonTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private User $admin;

    private Lesson $first;

    private Lesson $second;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        static::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;

        $now = Clock::get()->now();
        $this->admin = UserAssembler::new()->withRoles('ROLE_ADMIN')->assemble();
        $this->first = LessonAssembler::new()->withSchedule($now->modify('+3 days'))->assemble();
        $this->second = LessonAssembler::new()->withSchedule($now->modify('+8 days'))->assemble();
        foreach ([$this->admin, $this->first, $this->second] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
    }

    public function testALessonCannotBeMovedBackToTheOneItWasMovedFrom(): void
    {
        $booking = $this->book($this->first);
        $this->reschedule($booking, $this->first, $this->second);

        $this->assertRejected($booking, $this->second, $this->first);

        static::assertTrue($booking->findOccurrence($this->second->getId())?->isActive() ?? false);
        static::assertTrue($booking->hasActiveBookedLessons());
    }

    public function testALessonCannotBeRescheduledToItself(): void
    {
        $booking = $this->book($this->first);

        $this->assertRejected($booking, $this->first, $this->first);

        static::assertFalse($booking->isLessonRescheduled($this->first));
        static::assertTrue($booking->hasActiveBookedLessons());
    }

    public function testACarnetLessonCannotBeMovedOntoAnotherLessonOfTheSameCarnet(): void
    {
        $carnet = $this->book($this->first, $this->second);

        $this->assertRejected($carnet, $this->first, $this->second);

        static::assertSame(2, $carnet->getLessonStatusSummary()['booked']);
    }

    private function book(Lesson ...$lessons): Booking
    {
        $customer = UserAssembler::new()->assemble();
        $booking = BookingAssembler::new()
            ->withUser($customer)
            ->withLessons(...$lessons)
            ->withStatus(Booking::STATUS_ACTIVE)
            ->assemble();
        $this->em->persist($customer);
        $this->em->persist($booking);
        $this->em->flush();

        return $booking;
    }

    private function reschedule(Booking $booking, Lesson $from, Lesson $to): void
    {
        $handler = self::getContainer()->get(RescheduleLessonBookingHandler::class);
        static::assertInstanceOf(RescheduleLessonBookingHandler::class, $handler);
        $handler(new RescheduleLessonBooking($booking->getId(), $from->getId(), $to->getId(), $this->admin));
        $this->em->flush();
    }

    private function assertRejected(Booking $booking, Lesson $from, Lesson $to): void
    {
        try {
            $this->reschedule($booking, $from, $to);
            static::fail('Expected a reschedule to a lesson already in the booking to be rejected.');
        } catch (\RuntimeException $exception) {
            static::assertSame('Selected lesson is already part of this booking', $exception->getMessage());
        }
    }
}
