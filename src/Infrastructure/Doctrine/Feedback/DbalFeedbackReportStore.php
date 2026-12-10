<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Feedback;

use App\Application\Feedback\FeedbackReportStore;
use App\Application\Feedback\FeedbackSource;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class DbalFeedbackReportStore implements FeedbackReportStore
{
    public function __construct(
        private Connection $connection,
    ) {}

    #[\Override]
    public function activeDays(\DateTimeImmutable $sinceDay): array
    {
        $out = [];
        foreach ($this->connection->iterateAssociative('SELECT user_id, day FROM feedback_active_day WHERE day >= :since', [
            'since' => $sinceDay->format('Y-m-d'),
        ]) as $row) {
            $out[] = ['userId' => (int) $row['user_id'], 'day' => new \DateTimeImmutable((string) $row['day'])];
        }

        return $out;
    }

    #[\Override]
    public function bookingTimes(\DateTimeImmutable $since): array
    {
        /** @var list<string> $times */
        $times = $this->connection->fetchFirstColumn(
            "SELECT b.created_at FROM booking b JOIN \"user\" u ON u.id = b.user_id
            WHERE b.created_at >= :since AND u.roles <@ '[\"ROLE_USER\"]'::jsonb",
            ['since' => $since->format(FeedbackIds::TS)],
        );

        return array_map(static fn(string $at): \DateTimeImmutable => new \DateTimeImmutable($at), $times);
    }

    #[\Override]
    public function answers(\DateTimeImmutable $since): array
    {
        $out = [];
        foreach ($this->connection->iterateAssociative(
            "SELECT s.source, s.score, COALESCE(lm.title, '') AS title, s.answered_at FROM feedback_survey s
            LEFT JOIN lesson_metadata lm ON lm.id = s.workshop_id WHERE s.answered_at >= :since",
            ['since' => $since->format(FeedbackIds::TS)],
        ) as $row) {
            $out[] = [
                'source' => FeedbackSource::from((string) $row['source']),
                'score' => (int) $row['score'],
                'workshop' => (string) $row['title'],
                'answeredAt' => new \DateTimeImmutable((string) $row['answered_at']),
            ];
        }

        return $out;
    }

    #[\Override]
    public function comments(\DateTimeImmutable $since, int $limit): array
    {
        $out = [];
        foreach ($this->connection->iterateAssociative(
            "SELECT s.source, s.score, s.comment, COALESCE(lm.title, '') AS title FROM feedback_survey s
            LEFT JOIN lesson_metadata lm ON lm.id = s.workshop_id
            WHERE s.answered_at >= :since AND s.comment <> ''
            ORDER BY s.answered_at DESC, s.id DESC LIMIT :limit",
            ['since' => $since->format(FeedbackIds::TS), 'limit' => $limit],
            ['limit' => ParameterType::INTEGER],
        ) as $row) {
            $out[] = [
                'source' => FeedbackSource::from((string) $row['source']),
                'score' => (int) $row['score'],
                'comment' => (string) $row['comment'],
                'workshop' => (string) $row['title'],
            ];
        }

        return $out;
    }
}
