<?php

namespace App\Support;

use App\Models\CheckRollup;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Uptime and response-time figures derived from rollup rows. Pure functions
 * over already-loaded rollups, so a single monitor and a whole status page
 * compute the same numbers from the same windows; only how the rows are
 * fetched differs.
 */
final class RollupStats
{
    /**
     * Each reporting window: the rollup period it reads and how far back it goes.
     *
     * @var array<string, array{period: string, days: int}>
     */
    public const WINDOWS = [
        'day' => ['period' => 'hour', 'days' => 1],
        'week' => ['period' => 'day', 'days' => 7],
        'month' => ['period' => 'day', 'days' => 30],
    ];

    /** Rollup period ("hour" or "day") a window reads. */
    public static function period(string $window): string
    {
        return self::window($window)['period'];
    }

    /** Earliest period_start included in a window ending at the given instant. */
    public static function since(string $window, CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->subDays(self::window($window)['days']);
    }

    /**
     * The rows of a monitor's rollups that fall inside a window.
     *
     * @param  Collection<int, CheckRollup>  $rollups
     * @return Collection<int, CheckRollup>
     */
    public static function inWindow(Collection $rollups, string $window, CarbonInterface $at): Collection
    {
        $period = self::period($window);
        $since = self::since($window, $at);

        return $rollups
            ->filter(fn (CheckRollup $rollup) => $rollup->period === $period
                && $rollup->period_start->greaterThanOrEqualTo($since))
            ->values();
    }

    /**
     * Percentage of successful checks, rounded to two decimals; null when the
     * rows hold no checks.
     *
     * @param  Collection<int, CheckRollup>  $rollups
     */
    public static function uptimePercentage(Collection $rollups): ?float
    {
        $total = (int) $rollups->sum('checks_total');

        if ($total === 0) {
            return null;
        }

        $failed = (int) $rollups->sum('checks_failed');

        return round((1 - $failed / $total) * 100, 2);
    }

    /**
     * Average response time weighted by each row's check count; null when no
     * row has a response time.
     *
     * @param  Collection<int, CheckRollup>  $rollups
     */
    public static function averageResponseTime(Collection $rollups): ?int
    {
        $responsive = $rollups->whereNotNull('avg_response_time_ms');
        $weight = (int) $responsive->sum('checks_total');

        if ($weight === 0) {
            return null;
        }

        return (int) round($responsive->sum(fn (CheckRollup $r) => $r->avg_response_time_ms * $r->checks_total) / $weight);
    }

    /**
     * @return array{period: string, days: int}
     */
    private static function window(string $window): array
    {
        return self::WINDOWS[$window] ?? throw new InvalidArgumentException("Unknown uptime window [{$window}].");
    }
}
