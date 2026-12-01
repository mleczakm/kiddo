<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Component;

use Symfony\Component\Clock\Clock;

/**
 * The `week` LiveProp of the lesson listings is read from the URL (url: true) and is
 * client-writable: anything can arrive in it, while templates and repositories need a
 * real Y-m-d date. A malformed value falls back to the current week.
 *
 * Sentry WARSZTATOWNIA-D3: `?week=-…` crashed date_modify while rendering.
 */
final class WeekParameter
{
    public static function normalize(string $week): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $week);
        $errors = \DateTimeImmutable::getLastErrors();
        $valid = $date !== false && ($errors === false || $errors['warning_count'] === 0);

        return $valid ? $date->format('Y-m-d') : Clock::get()->now()->format('Y-m-d');
    }
}
