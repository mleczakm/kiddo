<?php

declare(strict_types=1);

namespace App\Application\Feedback;

use Symfony\Component\Clock\Clock;

/** The administrators' panel: aggregates only (see {@see FeedbackPolicy}). */
final readonly class FeedbackReport
{
    public function __construct(
        private FeedbackReportStore $store,
    ) {}

    /**
     * @param callable(FeedbackSource): string $sourceLabel
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Exception
     * @throws \ValueError
     */
    public function summary(int $days, callable $sourceLabel): FeedbackSummary
    {
        if (!in_array($days, FeedbackPolicy::PERIODS, true)) {
            $days = 30;
        }
        $start = Clock::get()
            ->now()
            ->setTime(0, 0)
            ->modify(sprintf('-%d days', $days - 1));
        $buckets = new FeedbackBuckets($start, $days);
        $activity = $this->activity($buckets, $start, $days);
        foreach ($this->store->bookingTimes($start) as $at) {
            $buckets->add($at, 'bookings');
        }

        $bySource = [];
        $byWorkshop = [];
        foreach ($this->store->answers($start) as $answer) {
            $buckets->add($answer['answeredAt'], 'ratings');
            $bySource[$answer['source']->value][] = $answer['score'];
            if ($answer['source'] === FeedbackSource::Lesson && $answer['workshop'] !== '') {
                $byWorkshop[$answer['workshop']][] = $answer['score'];
            }
        }
        $ratings = [];
        foreach (FeedbackSource::cases() as $source) {
            $scores = $bySource[$source->value] ?? [];
            if ($scores === []) {
                continue;
            }

            $ratings[] = FeedbackRating::fromCounts($sourceLabel($source), array_count_values($scores));
        }
        $workshops = [];
        foreach ($byWorkshop as $title => $scores) {
            $workshops[] = FeedbackRating::fromCounts($title, array_count_values($scores));
        }
        usort(
            $workshops,
            static fn(FeedbackRating $a, FeedbackRating $b): int => (
                [$b->enough(), $b->average(), $b->count] <=> [$a->enough(), $a->average(), $a->count]
            ),
        );

        return new FeedbackSummary(
            $days,
            new FeedbackActivity(
                $activity['active'],
                $activity['returning'],
                $activity['averageDaily'],
                $activity['stickiness'],
                $buckets->all(),
            ),
            $ratings,
            $workshops,
            $this->store->comments($start, 50),
        );
    }

    /**
     * @return array{active: int, returning: int, averageDaily: float, stickiness: int}
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Exception
     */
    private function activity(FeedbackBuckets $buckets, \DateTimeImmutable $start, int $days): array
    {
        $perUser = [];
        $pairs = 0;
        foreach ($this->store->activeDays($start) as $row) {
            if (!$buckets->addPerson($row['day'], $row['userId'])) {
                continue;
            }

            ++$pairs;
            $perUser[$row['userId']] = ($perUser[$row['userId']] ?? 0) + 1;
        }
        $active = count($perUser);
        $averageDaily = $pairs / max(1, $days);

        return [
            'active' => $active,
            'returning' => count(array_filter($perUser, static fn(int $n): bool => $n > 1)),
            'averageDaily' => $averageDaily,
            'stickiness' => $active > 0 ? (int) round((100 * $averageDaily) / $active) : 0,
        ];
    }
}
