<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** Answers and the person's choice about being asked. Every read takes the person's id: one never reaches another's. */
interface FeedbackAnswerStore
{
    /**
     * The person's survey created after $since, or null (someone else's, expired, unknown).
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     * @throws \ValueError
     */
    public function find(int $userId, string $id, \DateTimeImmutable $since): ?FeedbackSurveyView;

    /**
     * Stores the first answer; false when the survey is not the person's, expired or already answered.
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     */
    public function answer(
        int $userId,
        string $id,
        FeedbackAnswer $answer,
        \DateTimeImmutable $since,
        \DateTimeImmutable $now,
    ): bool;

    /**
     * The general rating sent with $key, if the person already sent it (a retry or a double click).
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     */
    public function findGeneral(int $userId, string $key): ?string;

    /** @throws \Doctrine\DBAL\Exception */
    public function countGeneralSince(int $userId, \DateTimeImmutable $since): int;

    /**
     * @return string the id of the answered general survey
     *
     * @throws \Doctrine\DBAL\Exception
     * @throws \Symfony\Component\Uid\Exception\InvalidArgumentException
     */
    public function addGeneral(int $userId, string $key, FeedbackAnswer $answer, \DateTimeImmutable $now): string;

    /** @throws \Doctrine\DBAL\Exception */
    public function isOptedOut(int $userId): bool;

    /** @throws \Doctrine\DBAL\Exception */
    public function optOut(int $userId, \DateTimeImmutable $now): void;

    /** @throws \Doctrine\DBAL\Exception */
    public function optIn(int $userId): void;
}
