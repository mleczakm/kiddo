<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/**
 * Days (a 7-day period) or weeks counted from the period's first day. Placed by calendar date, not elapsed time:
 * stored times are wall-clock times, and a day is not always 24 hours.
 */
final class FeedbackBuckets
{
    /** @var list<array{start: \DateTimeImmutable, activeUsers: int, bookings: int, ratings: int}> */
    private array $buckets = [];

    /** @var array<string, int> calendar day => bucket */
    private array $bucketOfDay = [];

    /** @var array<int, array<int, true>> bucket => people seen in it */
    private array $people = [];

    public function __construct(\DateTimeImmutable $start, int $days)
    {
        $step = $days === 7 ? 1 : 7;
        $left = 0;
        for ($d = 0; $d < $days; ++$d) {
            $day = $start->modify(sprintf('+%d days', $d));
            if ($left === 0) {
                $this->buckets[] = ['start' => $day, 'activeUsers' => 0, 'bookings' => 0, 'ratings' => 0];
                $left = $step;
            }
            --$left;
            $this->bucketOfDay[$day->format('Y-m-d')] = count($this->buckets) - 1;
        }
    }

    /** @param 'bookings'|'ratings' $counter */
    public function add(\DateTimeImmutable $at, string $counter): void
    {
        $i = $this->bucketOfDay[$at->format('Y-m-d')] ?? null;
        if ($i !== null) {
            ++$this->buckets[$i][$counter];
        }
    }

    /** False when the day is outside the period. */
    public function addPerson(\DateTimeImmutable $day, int $userId): bool
    {
        $i = $this->bucketOfDay[$day->format('Y-m-d')] ?? null;
        if ($i === null) {
            return false;
        }
        $this->people[$i][$userId] = true;
        $this->buckets[$i]['activeUsers'] = count($this->people[$i]);

        return true;
    }

    /** @return list<array{start: \DateTimeImmutable, activeUsers: int, bookings: int, ratings: int}> */
    public function all(): array
    {
        return $this->buckets;
    }
}
