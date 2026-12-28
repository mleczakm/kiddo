<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Component;

use App\Entity\Booking;
use App\Tests\Assembler\BookingAssembler;
use App\Tests\Assembler\LessonAssembler;
use App\Tests\Assembler\UserAssembler;
use App\UserInterface\Http\Component\CarnetsComponent;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

#[Group('functional')]
class CarnetsComponentTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    public function testCanRender(): void
    {
        $testComponent = $this->createLiveComponent(name: CarnetsComponent::class);

        static::assertStringContainsString('div', (string) $testComponent->render());
    }

    public function testConfirmedCarnetWithEveryLessonCancelledRendersEmptyProgress(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        static::assertInstanceOf(EntityManagerInterface::class, $em);

        $user = UserAssembler::new()->assemble();
        $first = LessonAssembler::new()
            ->withTitle('Cancelled carnet')
            ->withSchedule(new \DateTimeImmutable('+2 days 10:00'))
            ->assemble();
        $second = LessonAssembler::new()
            ->withTitle('Cancelled carnet')
            ->withSchedule(new \DateTimeImmutable('+9 days 10:00'))
            ->assemble();
        $booking = BookingAssembler::new()
            ->withUser($user)
            ->withLessons($first, $second)
            ->withStatus(Booking::STATUS_CONFIRMED)
            ->assemble();
        // The dashboard's per-lesson cancel leaves the booking itself confirmed.
        $booking->cancelLesson((string) $first->getId());
        $booking->cancelLesson((string) $second->getId());

        $em->persist($user);
        $em->persist($first);
        $em->persist($second);
        $em->persist($booking);
        $em->flush();

        $html = (string) $this->createLiveComponent(name: CarnetsComponent::class)->actingAs($user)->render();

        static::assertStringContainsString('Cancelled carnet', $html);
        static::assertStringContainsString('style="width: 0%;"', $html);
    }
}
