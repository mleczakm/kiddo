<?php

declare(strict_types=1);

namespace App\Application\Feedback;

/**
 * One group of 0–10 answers. Average, Net Promoter split and distribution are given only from MIN_RESPONSES answers:
 * with fewer, a single answer could be traced back to the one parent who gave it (and would not mean much anyway).
 */
final readonly class FeedbackRating
{
    public const int MIN_RESPONSES = 5;

    /** @param array<int, int> $counts score (0–10) => count, every score present */
    private function __construct(
        public string $label,
        public int $count,
        private array $counts,
    ) {}

    /** @param array<int, int> $counts score => count; scores outside 0–10 are ignored */
    public static function fromCounts(string $label, array $counts): self
    {
        $distribution = array_fill(0, 11, 0);
        foreach ($counts as $score => $count) {
            if (!($score >= 0 && $score <= 10 && $count > 0)) {
                continue;
            }

            $distribution[$score] += $count;
        }

        return new self($label, array_sum($distribution), $distribution);
    }

    public function enough(): bool
    {
        return $this->count >= self::MIN_RESPONSES;
    }

    /** @return array<int, int> score => count, empty below MIN_RESPONSES */
    public function distribution(): array
    {
        return $this->enough() ? $this->counts : [];
    }

    public function average(): float
    {
        if (!$this->enough()) {
            return 0.0;
        }
        $sum = 0;
        foreach ($this->counts as $score => $count) {
            $sum += $score * $count;
        }

        return $sum / $this->count;
    }

    /** Percent of answers 0–6. */
    public function detractors(): int
    {
        return $this->share(0, 6);
    }

    /** Percent of answers 7–8 (whatever the rounding of the other two leaves). */
    public function passives(): int
    {
        return $this->enough() ? 100 - $this->detractors() - $this->promoters() : 0;
    }

    /** Percent of answers 9–10. */
    public function promoters(): int
    {
        return $this->share(9, 10);
    }

    /** Net Promoter Score: promoters − detractors, −100…100. */
    public function nps(): int
    {
        return $this->promoters() - $this->detractors();
    }

    private function share(int $from, int $to): int
    {
        if (!$this->enough()) {
            return 0;
        }

        return (int) round((100 * array_sum(array_slice($this->counts, $from, $to - $from + 1))) / $this->count);
    }
}
