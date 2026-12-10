<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/** A survey as its owner sees it: the question and whether it was already answered. */
final readonly class FeedbackSurveyView
{
    public function __construct(
        public string $id,
        public FeedbackSource $source,
        public bool $answered,
        /** The workshop a lesson survey is about ('' otherwise). */
        public string $workshopTitle = '',
    ) {}
}
