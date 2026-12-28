<?php

declare(strict_types=1);

namespace App\Tests\Application\Chat;

use App\Application\Chat\ChatActor;
use App\Application\Chat\ChatToolRegistry;
use App\Entity\Booking;
use App\Entity\Lesson;
use App\Entity\User;
use App\Message\RescheduleLessonBooking;
use App\Tests\Assembler\BookingAssembler;
use App\Tests\Assembler\LessonAssembler;
use App\Tests\Assembler\UserAssembler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Zenstruck\Messenger\Test\InteractsWithMessenger;

/**
 * The reschedule itself runs on the async transport, so a refusal in its
 * handler never reaches the chat: the tools have to refuse up front instead of
 * confirming a move that will not happen.
 */
#[Group('functional')]
final class ChatToolsRescheduleLessonTest extends KernelTestCase
{
    use InteractsWithMessenger;

    private ChatToolRegistry $registry;

    private User $customer;

    private Lesson $first;

    private Lesson $second;

    private Lesson $free;

    private Booking $carnet;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        static::assertInstanceOf(EntityManagerInterface::class, $em);
        $registry = self::getContainer()->get(ChatToolRegistry::class);
        static::assertInstanceOf(ChatToolRegistry::class, $registry);
        $this->registry = $registry;

        $now = Clock::get()->now();
        $this->customer = UserAssembler::new()->assemble();
        $this->first = LessonAssembler::new()->withSchedule($now->modify('+3 days'))->assemble();
        $this->second = LessonAssembler::new()->withSchedule($now->modify('+10 days'))->assemble();
        $this->free = LessonAssembler::new()->withSchedule($now->modify('+17 days'))->assemble();
        $this->carnet = BookingAssembler::new()
            ->withUser($this->customer)
            ->withLessons($this->first, $this->second)
            ->withStatus(Booking::STATUS_ACTIVE)
            ->assemble();
        foreach ([$this->customer, $this->first, $this->second, $this->free, $this->carnet] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
    }

    /** @return iterable<string, array{string}> */
    public static function rescheduleTools(): iterable
    {
        yield 'customer tool' => ['user.reschedule_lesson'];
        yield 'admin tool' => ['admin.reschedule_lesson'];
    }

    #[DataProvider('rescheduleTools')]
    public function testALessonAlreadyInTheBookingIsRefusedInsteadOfConfirmed(string $tool): void
    {
        $result = $this->registry->call($tool, $this->actor(), $this->arguments($this->second));

        static::assertFalse($result->ok);
        static::assertSame('Selected lesson is already part of this booking', $result->error);
        $this->transport('async')->queue()->assertNotContains(RescheduleLessonBooking::class);
    }

    #[DataProvider('rescheduleTools')]
    public function testAnotherLessonIsStillAccepted(string $tool): void
    {
        $result = $this->registry->call($tool, $this->actor(), $this->arguments($this->free));

        static::assertTrue($result->ok, $result->error ?? $result->summary);
        $this->transport('async')->queue()->assertContains(RescheduleLessonBooking::class, 1);
    }

    private function actor(): ChatActor
    {
        return new ChatActor($this->customer, ['ROLE_ADMIN']);
    }

    /** @return array<string, mixed> */
    private function arguments(Lesson $target): array
    {
        return [
            'confirm' => true,
            'booking_id' => (string) $this->carnet->getId(),
            'lesson_id' => (string) $this->first->getId(),
            'new_lesson_id' => (string) $target->getId(),
        ];
    }
}
