<?php

namespace App\Trends;

use Brick\Math\BigRational;
use Carbon\CarbonImmutable;

final readonly class Trend
{
    public const int BASELINE = 4;

    private function __construct(private ?BigRational $baseline, private ?BigRational $ratio, private bool $new) {}

    public static function forWeek(WeeklyCounts $counts, int $theme, CarbonImmutable $week): self
    {
        $sum = BigRational::of(0);
        $weeks = 0;
        for ($i = 1; $i <= self::BASELINE; $i++) {
            $past = $counts->week($theme, $week->subWeeks($i));
            if ($past['comments'] > 0) {
                $sum = $sum->plus(BigRational::of($past['mentions'])->dividedBy($past['comments']));
                $weeks++;
            }
        }

        $current = $counts->week($theme, $week);
        if ($weeks === 0) {
            return new self(null, null, false);
        }

        // Compare fractions before converting the figures for display.
        $mean = $sum->dividedBy($weeks);
        if ($current['comments'] === 0) {
            return new self($mean, null, false);
        }
        if ($mean->isZero()) {
            return new self($mean, null, $current['mentions'] > 0);
        }

        return new self($mean, BigRational::of($current['mentions'])->dividedBy($current['comments'])->dividedBy($mean), false);
    }

    public function rises(string $factor): bool
    {
        return $this->new || ($this->ratio !== null && $this->ratio->isGreaterThanOrEqualTo($factor));
    }

    /** @return array{baseline_share: float|null, ratio: float|string|null} */
    public function figures(): array
    {
        return ['baseline_share' => $this->baseline?->toFloat(), 'ratio' => $this->new ? 'new' : $this->ratio?->toFloat()];
    }
}
