<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** The raw material of the panel's aggregates. */
interface FeedbackReportStore
{
    /**
     * @return list<array{userId: int, day: \DateTimeImmutable}>
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Exception
     */
    public function activeDays(\DateTimeImmutable $sinceDay): array;

    /**
     * @return list<\DateTimeImmutable> creation times of bookings made by customers
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Exception
     */
    public function bookingTimes(\DateTimeImmutable $since): array;

    /**
     * @return list<array{source: FeedbackSource, score: int, workshop: string, answeredAt: \DateTimeImmutable}>
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Exception
     * @throws \ValueError
     */
    public function answers(\DateTimeImmutable $since): array;

    /**
     * @return list<array{source: FeedbackSource, score: int, comment: string, workshop: string}> newest first
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \ValueError
     */
    public function comments(\DateTimeImmutable $since, int $limit): array;
}
