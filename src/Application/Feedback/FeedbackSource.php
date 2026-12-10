<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/**
 * What a rating is about. "general" is given on the person's own initiative (the floating button); "booking" and
 * "lesson" are asked about a booking the person made and a lesson their child took part in.
 */
enum FeedbackSource: string
{
    case General = 'general';
    case Booking = 'booking';
    case Lesson = 'lesson';

    /** Translation key (messages domain) of the question. */
    public function questionKey(): string
    {
        return 'feedback.question.' . $this->value;
    }

    /** Translation key (messages domain) of the source's name in the panel. */
    public function labelKey(): string
    {
        return 'admin_feedback.source.' . $this->value;
    }
}
