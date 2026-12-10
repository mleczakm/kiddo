<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Feedback;

use App\Application\Feedback\FeedbackRequestStore;
use App\Application\Feedback\FeedbackSource;
use App\Application\Feedback\FeedbackSurveyView;
use App\Entity\Booking;
use App\Entity\BookingOccurrence;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Plain SQL on purpose: asking takes a row lock on the person's preference (FOR UPDATE), and opening surveys is an
 * idempotent INSERT … SELECT … ON CONFLICT DO NOTHING.
 */
final readonly class DbalFeedbackRequestStore implements FeedbackRequestStore
{
    /** A booked lesson that took place for the family: not cancelled, not moved away, lesson not cancelled. */
    private const string FINISHED_LESSON = <<<'SQL'
        FROM booking_occurrence bo
        JOIN booking b ON b.id = bo.booking_id
        JOIN lesson l ON l.id = bo.lesson_id
        JOIN lesson_metadata lm ON lm.id = l.metadata_id
        WHERE bo.status IN (:occurrenceStatuses) AND b.status IN (:bookingStatuses) AND l.status = 'active'
          AND l.schedule + lm.duration * INTERVAL '1 minute' BETWEEN :since AND :now
        SQL;

    private const array FINISHED_LESSON_TYPES = [
        'occurrenceStatuses' => ArrayParameterType::STRING,
        'bookingStatuses' => ArrayParameterType::STRING,
    ];

    public function __construct(
        private Connection $connection,
    ) {}

    #[\Override]
    public function recordActiveDay(int $userId, \DateTimeImmutable $day): void
    {
        $this->connection->executeStatement('INSERT INTO feedback_active_day (user_id, day) VALUES (:user, :day) ON CONFLICT DO NOTHING', [
            'user' => $userId,
            'day' => $day->format('Y-m-d'),
        ]);
    }

    #[\Override]
    public function openSurveys(int $userId, \DateTimeImmutable $since, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            "INSERT INTO feedback_survey (id, user_id, source, subject, workshop_id, created_at)
            SELECT gen_random_uuid(), b.user_id, 'lesson', bo.id::text, l.metadata_id, l.schedule + lm.duration * INTERVAL '1 minute' "
            . self::FINISHED_LESSON
            . ' AND b.user_id = :user ON CONFLICT (user_id, source, subject) DO NOTHING',
            self::finishedLessonParams($since, $now) + ['user' => $userId],
            self::FINISHED_LESSON_TYPES,
        );
        $this->connection->executeStatement("INSERT INTO feedback_survey (id, user_id, source, subject, created_at)
            SELECT gen_random_uuid(), b.user_id, 'booking', b.id::text, b.created_at FROM booking b
            WHERE b.user_id = :user AND b.status <> :cancelled AND b.created_at BETWEEN :since AND :now
            ON CONFLICT (user_id, source, subject) DO NOTHING", [
            'user' => $userId,
            'cancelled' => Booking::STATUS_CANCELLED,
            'since' => $since->format(FeedbackIds::TS),
            'now' => $now->format(FeedbackIds::TS),
        ]);
    }

    #[\Override]
    public function usersWithFinishedLessons(\DateTimeImmutable $since, \DateTimeImmutable $now): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT b.user_id ' . self::FINISHED_LESSON . ' ORDER BY b.user_id',
            self::finishedLessonParams($since, $now),
            self::FINISHED_LESSON_TYPES,
        );

        return array_map(intval(...), $ids);
    }

    #[\Override]
    public function ask(
        int $userId,
        array $sources,
        \DateTimeImmutable $freshSince,
        \DateTimeImmutable $cooldownSince,
        \DateTimeImmutable $now,
    ): ?FeedbackSurveyView {
        $this->connection->beginTransaction();
        $committed = false;
        try {
            $survey = $this->mayAsk($userId, $cooldownSince) ? $this->pick($userId, $sources, $freshSince) : null;
            if ($survey !== null) {
                $this->markAsked($userId, $survey, $now);
            }
            $this->connection->commit();
            $committed = true;

            return $survey === null
                ? null
                : new FeedbackSurveyView(
                    FeedbackIds::toUrl($survey['id']),
                    FeedbackSource::from($survey['source']),
                    false,
                    $survey['title'],
                );
        } finally {
            if (!$committed) {
                $this->connection->rollBack();
            }
        }
    }

    #[\Override]
    public function purge(\DateTimeImmutable $activeDaysBefore, \DateTimeImmutable $surveysBefore): void
    {
        $this->connection->executeStatement('DELETE FROM feedback_active_day WHERE day < :before', [
            'before' => $activeDaysBefore->format('Y-m-d'),
        ]);
        $this->connection->executeStatement('DELETE FROM feedback_survey WHERE created_at < :before', [
            'before' => $surveysBefore->format(FeedbackIds::TS),
        ]);
    }

    /**
     * Locks the person's preference row for the rest of the transaction.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    private function mayAsk(int $userId, \DateTimeImmutable $cooldownSince): bool
    {
        $this->connection->executeStatement('INSERT INTO feedback_preference (user_id) VALUES (:user) ON CONFLICT DO NOTHING', [
            'user' => $userId,
        ]);
        /** @var array{last_asked_at: ?string, opted_out_at: ?string}|false $preference */
        $preference = $this->connection->fetchAssociative('SELECT last_asked_at, opted_out_at FROM feedback_preference WHERE user_id = :user FOR UPDATE', [
            'user' => $userId,
        ]);

        return (
            $preference !== false
            && $preference['opted_out_at'] === null
            && (
                $preference['last_asked_at'] === null
                || $preference['last_asked_at'] <= $cooldownSince->format(FeedbackIds::TS)
            )
        );
    }

    /**
     * @param non-empty-list<FeedbackSource> $sources
     *
     * @return array{id: string, source: string, title: string}|null
     *
     * @throws \Doctrine\DBAL\Exception
     */
    private function pick(int $userId, array $sources, \DateTimeImmutable $freshSince): ?array
    {
        /** @var array{id: string, source: string, title: string}|false $row */
        $row = $this->connection->fetchAssociative(
            "SELECT s.id, s.source, COALESCE(lm.title, '') AS title FROM feedback_survey s
            LEFT JOIN lesson_metadata lm ON lm.id = s.workshop_id
            WHERE s.user_id = :user AND s.source IN (:sources) AND s.answered_at IS NULL AND s.prompted_at IS NULL
              AND s.created_at >= :fresh
            ORDER BY (s.source = 'lesson') DESC, s.created_at DESC, s.id DESC LIMIT 1",
            [
                'user' => $userId,
                'sources' => array_map(static fn(FeedbackSource $s): string => $s->value, $sources),
                'fresh' => $freshSince->format(FeedbackIds::TS),
            ],
            ['sources' => ArrayParameterType::STRING],
        );

        return $row === false ? null : $row;
    }

    /**
     * @param array{id: string, source: string, title: string} $survey
     *
     * @throws \Doctrine\DBAL\Exception
     */
    private function markAsked(int $userId, array $survey, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement('UPDATE feedback_survey SET prompted_at = :now WHERE id = :id', [
            'now' => $now->format(FeedbackIds::TS),
            'id' => $survey['id'],
        ]);
        $this->connection->executeStatement('UPDATE feedback_preference SET last_asked_at = :now WHERE user_id = :user', [
            'now' => $now->format(FeedbackIds::TS),
            'user' => $userId,
        ]);
    }

    /** @return array<string, mixed> */
    private static function finishedLessonParams(\DateTimeImmutable $since, \DateTimeImmutable $now): array
    {
        return [
            'occurrenceStatuses' => [
                BookingOccurrence::STATUS_RESERVED,
                BookingOccurrence::STATUS_CONFIRMED,
                BookingOccurrence::STATUS_ATTENDED,
            ],
            'bookingStatuses' => [Booking::STATUS_ACTIVE, Booking::STATUS_PAST],
            'since' => $since->format(FeedbackIds::TS),
            'now' => $now->format(FeedbackIds::TS),
        ];
    }
}
