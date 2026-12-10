<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Feedback;

use App\Application\Feedback\FeedbackAnswer;
use App\Application\Feedback\FeedbackAnswerStore;
use App\Application\Feedback\FeedbackSource;
use App\Application\Feedback\FeedbackSurveyView;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Ulid;

final readonly class DbalFeedbackAnswerStore implements FeedbackAnswerStore
{
    public function __construct(
        private Connection $connection,
    ) {}

    #[\Override]
    public function find(int $userId, string $id, \DateTimeImmutable $since): ?FeedbackSurveyView
    {
        $uuid = FeedbackIds::toUuid($id);
        if ($uuid === null) {
            return null;
        }
        /** @var array{id: string, source: string, answered: bool, title: string}|false $row */
        $row = $this->connection->fetchAssociative(
            "SELECT s.id, s.source, s.answered_at IS NOT NULL AS answered, COALESCE(lm.title, '') AS title
            FROM feedback_survey s LEFT JOIN lesson_metadata lm ON lm.id = s.workshop_id
            WHERE s.id = :id AND s.user_id = :user AND s.created_at >= :since",
            ['id' => $uuid, 'user' => $userId, 'since' => $since->format(FeedbackIds::TS)],
        );
        if ($row === false) {
            return null;
        }

        return new FeedbackSurveyView(
            FeedbackIds::toUrl($row['id']),
            FeedbackSource::from($row['source']),
            $row['answered'],
            $row['title'],
        );
    }

    #[\Override]
    public function answer(
        int $userId,
        string $id,
        FeedbackAnswer $answer,
        \DateTimeImmutable $since,
        \DateTimeImmutable $now,
    ): bool {
        $uuid = FeedbackIds::toUuid($id);
        if ($uuid === null) {
            return false;
        }

        return $this->connection->executeStatement(
            'UPDATE feedback_survey SET score = :score, comment = :comment, answered_at = :now
                WHERE id = :id AND user_id = :user AND answered_at IS NULL AND created_at >= :since',
            [
                'score' => $answer->score,
                'comment' => $answer->comment,
                'now' => $now->format(FeedbackIds::TS),
                'id' => $uuid,
                'user' => $userId,
                'since' => $since->format(FeedbackIds::TS),
            ],
        ) > 0;
    }

    #[\Override]
    public function findGeneral(int $userId, string $key): ?string
    {
        $id = $this->connection->fetchOne("SELECT id FROM feedback_survey WHERE user_id = :user AND source = 'general' AND subject = :key", [
            'user' => $userId,
            'key' => $key,
        ]);

        return is_string($id) ? FeedbackIds::toUrl($id) : null;
    }

    #[\Override]
    public function countGeneralSince(int $userId, \DateTimeImmutable $since): int
    {
        $count = $this->connection->fetchOne("SELECT COUNT(*) FROM feedback_survey WHERE user_id = :user AND source = 'general' AND created_at >= :since", [
            'user' => $userId,
            'since' => $since->format(FeedbackIds::TS),
        ]);

        return is_numeric($count) ? (int) $count : 0;
    }

    #[\Override]
    public function addGeneral(int $userId, string $key, FeedbackAnswer $answer, \DateTimeImmutable $now): string
    {
        $id = new Ulid();
        $this->connection->executeStatement("INSERT INTO feedback_survey (id, user_id, source, subject, created_at, answered_at, score, comment)
            VALUES (:id, :user, 'general', :key, :now, :now, :score, :comment)
            ON CONFLICT (user_id, source, subject) DO NOTHING", [
            'id' => $id->toRfc4122(),
            'user' => $userId,
            'key' => $key,
            'now' => $now->format(FeedbackIds::TS),
            'score' => $answer->score,
            'comment' => $answer->comment,
        ]);

        // a concurrent twin of this form may have won the insert: its survey is this rating
        return $this->findGeneral($userId, $key) ?? $id->toBase32();
    }

    #[\Override]
    public function isOptedOut(int $userId): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM feedback_preference WHERE user_id = :user AND opted_out_at IS NOT NULL', [
            'user' => $userId,
        ]) !== false;
    }

    #[\Override]
    public function optOut(int $userId, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'INSERT INTO feedback_preference (user_id, opted_out_at) VALUES (:user, :at)
            ON CONFLICT (user_id) DO UPDATE SET opted_out_at = EXCLUDED.opted_out_at',
            ['user' => $userId, 'at' => $now->format(FeedbackIds::TS)],
        );
    }

    #[\Override]
    public function optIn(int $userId): void
    {
        $this->connection->executeStatement('UPDATE feedback_preference SET opted_out_at = NULL WHERE user_id = :user', [
            'user' => $userId,
        ]);
    }
}
