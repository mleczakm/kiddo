<?php

declare(strict_types=1);

namespace App\Application\Feedback;

use App\Entity\User;
use Symfony\Component\Clock\Clock;

/** Counting visits and asking for ratings, rationed as {@see FeedbackPolicy} describes. */
final readonly class FeedbackRequests
{
    public function __construct(
        private FeedbackRequestStore $store,
    ) {}

    /** @throws \Doctrine\DBAL\Exception */
    public function recordVisit(User $user): void
    {
        $id = $user->getId();
        if ($id === null || !FeedbackPolicy::isCustomer($user)) {
            return;
        }
        $this->store->recordActiveDay($id, Clock::get()->now()->setTime(0, 0));
    }

    /**
     * The in-app question to show now, if any (it counts as asked once returned).
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function takePrompt(User $user): ?FeedbackSurveyView
    {
        $id = $user->getId();
        if ($id === null || !FeedbackPolicy::isCustomer($user)) {
            return null;
        }
        $now = Clock::get()->now();
        $fresh = $now->modify(sprintf('-%d days', FeedbackPolicy::FRESH_DAYS));
        $this->store->openSurveys($id, $fresh, $now);

        return $this->store->ask(
            $id,
            [FeedbackSource::Lesson, FeedbackSource::Booking],
            $fresh,
            self::cooldownSince($now),
            $now,
        );
    }

    /**
     * Picks whom to ask, by e-mail, about a lesson their child took part in during the last day.
     *
     * @param callable(int): ?User $users
     *
     * @return list<array{user: User, survey: FeedbackSurveyView}>
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function askAboutFinishedLessons(callable $users): array
    {
        $now = Clock::get()->now();
        $since = $now->modify('-1 day');
        $out = [];
        foreach ($this->store->usersWithFinishedLessons($since, $now) as $userId) {
            $user = $users($userId);
            if ($user === null || !FeedbackPolicy::isCustomer($user)) {
                continue;
            }
            $this->store->openSurveys($userId, $since, $now);
            $survey = $this->store->ask($userId, [FeedbackSource::Lesson], $since, self::cooldownSince($now), $now);
            if ($survey !== null) {
                $out[] = ['user' => $user, 'survey' => $survey];
            }
        }

        return $out;
    }

    /** @throws \Doctrine\DBAL\Exception */
    public function purge(): void
    {
        $now = Clock::get()->now();
        $this->store->purge(
            $now->setTime(0, 0)->modify(sprintf('-%d days', FeedbackPolicy::ACTIVE_KEEP_DAYS)),
            $now->modify(sprintf('-%d days', FeedbackPolicy::SURVEY_KEEP_DAYS)),
        );
    }

    private static function cooldownSince(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', FeedbackPolicy::COOLDOWN_DAYS));
    }
}
