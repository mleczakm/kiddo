<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Component;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

/**
 * Sentry WARSZTATOWNIA-D3: a malformed `?week=` reached the template unchecked.
 */
#[Group('unit')]
final class UpcomingLessonsWeekNormalizationTest extends UpcomingLessonsTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedWeeks(): iterable
    {
        yield 'leading dash' => ['-'];
        yield 'garbage' => ['--1 OR 1=1'];
        yield 'empty' => [''];
        yield 'impossible date' => ['2024-02-31'];
        yield 'datetime' => ['2024-02-21 10:00'];
    }

    #[DataProvider('malformedWeeks')]
    public function testMalformedWeekFallsBackToToday(string $week): void
    {
        Clock::set(new MockClock('2024-02-20 14:30:00'));
        $this->component->week = $week;

        $this->component->normalizeWeek();

        static::assertSame('2024-02-20', $this->component->week);
        static::assertSame('2024-02-20', $this->component->getWeekStart()->format('Y-m-d'));
    }

    public function testValidWeekIsKept(): void
    {
        Clock::set(new MockClock('2024-02-20 14:30:00'));
        $this->component->week = '2024-03-10';

        $this->component->normalizeWeek();

        static::assertSame('2024-03-10', $this->component->week);
    }
}
