<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** Activity days and the rationed requests for a rating. Times are wall-clock times of the application's zone. */
interface FeedbackRequestStore
{
    /** @throws \Doctrine\DBAL\Exception */
    public function recordActiveDay(int $userId, \DateTimeImmutable $day): void;

    /**
     * Opens (idempotently) the surveys about the person's bookings created and lessons that ended in [$since, $now]:
     * one per booking and one per booked lesson that was neither cancelled nor moved.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function openSurveys(int $userId, \DateTimeImmutable $since, \DateTimeImmutable $now): void;

    /**
     * @return list<int> people with a booked lesson that ended in [$since, $now]
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function usersWithFinishedLessons(\DateTimeImmutable $since, \DateTimeImmutable $now): array;

    /**
     * Asks the person if they may be asked now: they did not opt out and were not asked after $cooldownSince. Then the
     * newest unanswered, never-asked survey of $sources created after $freshSince (lessons before bookings) is marked
     * as asked and the cooldown starts. Serialised per person, so two tabs or a tab and the mailer never both ask.
     *
     * @param non-empty-list<FeedbackSource> $sources
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function ask(
        int $userId,
        array $sources,
        \DateTimeImmutable $freshSince,
        \DateTimeImmutable $cooldownSince,
        \DateTimeImmutable $now,
    ): ?FeedbackSurveyView;

    /** @throws \Doctrine\DBAL\Exception */
    public function purge(\DateTimeImmutable $activeDaysBefore, \DateTimeImmutable $surveysBefore): void;
}
