<?php

declare(strict_types=1);

namespace App\Application\Feedback;

use App\Entity\User;
use Symfony\Component\Clock\Clock;

/** Reading and answering surveys, and the person's choice about being asked. */
final readonly class FeedbackAnswers
{
    public function __construct(
        private FeedbackAnswerStore $store,
    ) {}

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function survey(User $user, string $id): ?FeedbackSurveyView
    {
        $userId = $user->getId();

        return $userId === null ? null : $this->store->find($userId, $id, self::linkSince());
    }

    /**
     * Idempotent: a repeated answer (a retry, a second tab) keeps the first one and succeeds. False: not the person's
     * survey, or expired.
     *
     * @throws InvalidFeedback
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function answer(User $user, string $id, ?int $score, string $comment): bool
    {
        $answer = FeedbackAnswer::fromInput($score, $comment);
        $userId = $user->getId();
        if ($userId === null) {
            return false;
        }
        if ($this->store->answer($userId, $id, $answer, self::linkSince(), Clock::get()->now())) {
            return true;
        }

        return $this->store->find($userId, $id, self::linkSince()) !== null;
    }

    /**
     * A rating given on the person's own initiative; $key comes with the form, so a resent form is the same rating.
     *
     * @return string the survey id
     *
     * @throws InvalidFeedback
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     */
    public function answerGeneral(User $user, string $key, ?int $score, string $comment): string
    {
        $userId = $user->getId();
        if ($userId === null || preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key) !== 1) {
            throw new InvalidFeedback('feedback.error.stale_form');
        }
        $answer = FeedbackAnswer::fromInput($score, $comment);
        $existing = $this->store->findGeneral($userId, $key);
        if ($existing !== null) {
            return $existing;
        }
        $now = Clock::get()->now();
        if ($this->store->countGeneralSince($userId, $now->setTime(0, 0)) >= FeedbackPolicy::GENERAL_DAILY_LIMIT) {
            throw new InvalidFeedback('feedback.error.daily_limit');
        }

        return $this->store->addGeneral($userId, $key, $answer, $now);
    }

    /** @throws \Doctrine\DBAL\Exception */
    public function isOptedOut(User $user): bool
    {
        $id = $user->getId();

        return $id !== null && $this->store->isOptedOut($id);
    }

    /** @throws \Doctrine\DBAL\Exception */
    public function optOut(User $user): void
    {
        $id = $user->getId();
        if ($id !== null) {
            $this->store->optOut($id, Clock::get()->now());
        }
    }

    /** @throws \Doctrine\DBAL\Exception */
    public function optIn(User $user): void
    {
        $id = $user->getId();
        if ($id !== null) {
            $this->store->optIn($id);
        }
    }

    private static function linkSince(): \DateTimeImmutable
    {
        return Clock::get()->now()->modify(sprintf('-%d days', FeedbackPolicy::LINK_DAYS));
    }
}
