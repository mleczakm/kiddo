<?php

declare(strict_types=1);

namespace App\Application\Feedback;

use App\Entity\User;

/**
 * Customer feedback and activity, ported from SprintSpaces' product telemetry.
 *
 * - Ratings are 0–10 with an optional comment. A parent can rate the site at any time (the floating button); the site
 *   asks about a booking they made and about a lesson their child took part in ({@see FeedbackRequests}).
 * - Asking interrupts, so it is rationed: at most once per COOLDOWN_DAYS per person across the in-app bubble and
 *   e-mail, only about something from the last FRESH_DAYS, never after "don't ask me". A rating link stays valid for
 *   LINK_DAYS and only for its owner ({@see FeedbackAnswers}).
 * - Staff (any role beyond a customer's) and impersonated sessions are neither counted nor asked.
 * - The panel shows aggregates only; comments are shown without names to administrators ({@see FeedbackReport}).
 * - Active days are kept ACTIVE_KEEP_DAYS, surveys SURVEY_KEEP_DAYS; anonymising an account drops its comments.
 */
final class FeedbackPolicy
{
    public const int COOLDOWN_DAYS = 7;
    public const int FRESH_DAYS = 7;
    public const int LINK_DAYS = 30;
    public const int ACTIVE_KEEP_DAYS = 90;
    public const int SURVEY_KEEP_DAYS = 365;
    public const int GENERAL_DAILY_LIMIT = 5;
    public const int COMMENT_MAX = 2000;
    public const array PERIODS = [7, 30, 90];

    private function __construct() {}

    public static function isCustomer(User $user): bool
    {
        return array_diff($user->getRoles(), ['ROLE_USER']) === [] && !$user->getLifecycle()->isClosed();
    }
}
