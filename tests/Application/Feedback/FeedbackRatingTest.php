<?php

declare(strict_types=1);

namespace App\Tests\Application\Feedback;

use App\Application\Feedback\FeedbackRating;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class FeedbackRatingTest extends TestCase
{
    public function testFewerThanFiveAnswersRevealNothingButTheirCount(): void
    {
        $rating = FeedbackRating::fromCounts('Zajęcia', [10 => 4]);

        static::assertSame(4, $rating->count);
        static::assertFalse($rating->enough());
        static::assertSame([], $rating->distribution());
        static::assertSame(0.0, $rating->average());
        static::assertSame(0, $rating->nps());
    }

    public function testNetPromoterSplit(): void
    {
        // detractors 0 and 6, passive 8, promoters 9, 10, 10
        $rating = FeedbackRating::fromCounts('Zajęcia', [0 => 1, 6 => 1, 8 => 1, 9 => 1, 10 => 2, 11 => 5, -1 => 3]);

        static::assertTrue($rating->enough());
        static::assertSame(6, $rating->count);
        static::assertSame(33, $rating->detractors());
        static::assertSame(17, $rating->passives());
        static::assertSame(50, $rating->promoters());
        static::assertSame(17, $rating->nps());
        static::assertEqualsWithDelta(43 / 6, $rating->average(), 0.0001);
        static::assertSame(2, $rating->distribution()[10]);
    }
}
