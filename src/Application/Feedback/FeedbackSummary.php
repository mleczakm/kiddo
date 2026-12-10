<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** What the administrators' panel shows: aggregates only, never a person's name or activity. */
final readonly class FeedbackSummary
{
    /**
     * @param list<FeedbackRating> $ratings by source
     * @param list<FeedbackRating> $workshops lesson ratings by workshop, best first
     * @param list<array{source: FeedbackSource, score: int, comment: string, workshop: string}> $comments newest first
     */
    public function __construct(
        public int $days,
        public FeedbackActivity $activity,
        public array $ratings,
        public array $workshops,
        public array $comments,
    ) {}
}
