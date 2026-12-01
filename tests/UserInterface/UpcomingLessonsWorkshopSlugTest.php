<?php

declare(strict_types=1);

namespace App\Tests\UserInterface;

use App\Entity\Lesson;
use App\Entity\WorkshopType;
use App\Tests\Assembler\LessonAssembler;
use App\Tests\Assembler\LessonMetadataAssembler;
use App\Tests\Assembler\SeriesAssembler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

#[Group('functional')]
final class UpcomingLessonsWorkshopSlugTest extends WebTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testHomepageRendersWorkshopSlugLinksForUpcomingLessons(): void
    {
        Clock::set(new MockClock('2024-02-20 08:00:00'));

        $client = static::createClient();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $schedule = new \DateTimeImmutable('2024-02-21 10:30:00');
        $lesson = $this->persistLessonWithSeries($em, 'Bałaganki', $schedule);

        $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('a[href*="/warsztaty/balaganki"]');
        $this->assertSelectorExists('a[href*="date=2024-02-21"]');
        $this->assertSelectorExists('a[href*="hour=10"]');
    }

    public function testHomepageDoesNotFailWhenLessonSlugIsMissing(): void
    {
        Clock::set(new MockClock('2024-02-20 08:00:00'));

        $client = static::createClient();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $schedule = new \DateTimeImmutable('2024-02-21 10:30:00');
        $lesson = $this->persistLessonWithSeries($em, 'Senso Bobasy', $schedule);

        // Simulate legacy rows that still have an empty slug in the database.
        $em->getConnection()->update(
            'lesson_metadata',
            [
                'slug' => '',
            ],
            [
                'id' => $lesson->getMetadata()->getId()->toRfc4122(),
            ],
        );
        $em->clear();

        $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        static::assertStringContainsString('/warsztaty?week=2024-02-21', $content);
        static::assertStringNotContainsString('/warsztaty/senso-bobasy', $content);
    }

    public function testWorkshopBySlugOpensMatchingModal(): void
    {
        Clock::set(new MockClock('2024-02-20 08:00:00'));

        $client = static::createClient();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $schedule = new \DateTimeImmutable('2024-02-21 10:30:00');
        $this->persistLessonWithSeries($em, 'Bałaganki', $schedule);

        $client->request('GET', '/warsztaty/balaganki?date=2024-02-21&hour=10:30');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-modal-state="open"]');
        static::assertStringContainsString('Bałaganki', (string) $client->getResponse()->getContent());
    }

    /**
     * Sentry WARSZTATOWNIA-D2: a slug-only link to a workshop with several upcoming
     * dates threw NonUniqueResultException instead of opening the earliest one.
     */
    public function testWorkshopBySlugWithSeveralUpcomingDatesOpensTheEarliest(): void
    {
        Clock::set(new MockClock('2024-02-20 08:00:00'));

        $client = static::createClient();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $first = $this->persistLessonWithSeries($em, 'Bałaganki', new \DateTimeImmutable('2024-02-21 10:30:00'));
        $series = $first->getSeries();
        static::assertNotNull($series);
        foreach (['2024-02-23 10:30:00', '2024-03-05 10:30:00'] as $later) {
            $lesson = LessonAssembler::new()
                ->withMetadata($first->getMetadata())
                ->withSchedule(new \DateTimeImmutable($later))
                ->assemble();
            $lesson->setSeries($series);
            $em->persist($lesson);
        }
        $em->flush();

        // Within the 7-day window, then past it (only the March date left).
        $client->request('GET', '/warsztaty/balaganki');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-modal-state="open"]');
        static::assertStringContainsString('2024-02-21', (string) $client->getResponse()->getContent());

        Clock::set(new MockClock('2024-02-24 08:00:00'));
        $client->request('GET', '/warsztaty/balaganki');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-modal-state="open"]');
    }

    /**
     * Sentry WARSZTATOWNIA-D3: the UpcomingLessons component reads `week` from the URL
     * itself, so a malformed value crashed the page even though the action sanitised it.
     */
    public function testWorkshopsPageSurvivesMalformedWeekParameter(): void
    {
        Clock::set(new MockClock('2024-02-20 08:00:00'));

        $client = static::createClient();
        $client->request('GET', '/warsztaty?week=-');

        $this->assertResponseIsSuccessful();
    }

    private function persistLessonWithSeries(
        EntityManagerInterface $em,
        string $title,
        \DateTimeImmutable $schedule,
    ): Lesson {
        $series = SeriesAssembler::new()->withType(WorkshopType::WEEKLY)->assemble();
        $lesson = LessonAssembler::new()
            ->withMetadata(LessonMetadataAssembler::new()->withTitle($title)->withTitle($title)->assemble())
            ->withSchedule($schedule)
            ->assemble();
        $lesson->setSeries($series);

        $em->persist($series);
        $em->persist($lesson);
        $em->flush();

        return $lesson;
    }
}
