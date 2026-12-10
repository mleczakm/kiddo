<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** A validated rating: a score 0–10 and a trimmed comment of at most FeedbackPolicy::COMMENT_MAX characters. */
final readonly class FeedbackAnswer
{
    private function __construct(
        public int $score,
        public string $comment,
    ) {}

    /** @throws InvalidFeedback */
    public static function fromInput(?int $score, string $comment): self
    {
        if ($score === null || $score < 0 || $score > 10) {
            throw new InvalidFeedback('feedback.error.score');
        }
        $comment = trim($comment);
        if (
            !mb_check_encoding($comment, 'UTF-8')
            || str_contains($comment, "\0")
            || mb_strlen($comment) > FeedbackPolicy::COMMENT_MAX
        ) {
            throw new InvalidFeedback('feedback.error.comment');
        }

        return new self($score, $comment);
    }
}
