<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Component;

use App\Entity\Lesson;
use App\Infrastructure\Doctrine\Repository\LessonRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\Clock;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class UpcomingLessonsComponent extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp(writable: true, url: true)]
    public string $week;

    public function __construct(
        private readonly LessonRepository $lessonRepository,
    ) {
        $this->week = Clock::get()->now()->format('Y-m-d');
    }

    #[PostMount]
    #[PostHydrate]
    public function normalizeWeek(): void
    {
        $this->week = WeekParameter::normalize($this->week);
    }

    /**
     * @return Lesson[]
     */
    public function getLessons(): array
    {
        $startDate = new \DateTimeImmutable($this->week);
        $endDate = $startDate->modify('+7 days');

        return array_values(array_filter(
            // Always fetch cancelled lessons too; the template groups them into
            // the shared "inactive reservations" disclosure.
            $this->lessonRepository->findUpcomingInRange($startDate, $endDate, true),
            static fn(Lesson $lesson): bool => $lesson->isPubliclyVisible(),
        ));
    }

    public function getWeekStart(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->week);
    }

    public function getWeekEnd(): \DateTimeImmutable
    {
        return $this->getWeekStart()->modify('+7 days');
    }
}
