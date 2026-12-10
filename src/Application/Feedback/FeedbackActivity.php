<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** Visits of signed-in customers over a period, without saying who. */
final readonly class FeedbackActivity
{
    /**
     * @param list<array{start: \DateTimeImmutable, activeUsers: int, bookings: int, ratings: int}> $buckets days (7-day
     *        period) or weeks counted from the period's first day
     */
    public function __construct(
        public int $activeUsers,
        /** Of them, active on at least two days. */
        public int $returning,
        public float $averageDaily,
        /** Average daily active people as a percentage of everyone active in the period (DAU/MAU). */
        public int $stickiness,
        public array $buckets,
    ) {}
}
