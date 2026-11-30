<?php

namespace App\Console\Commands;

use App\Jobs\RunHttpCheck;
use App\Models\Monitor;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DispatchDueChecks extends Command
{
    protected $signature = 'uptime:dispatch-checks';

    protected $description = 'Claim due monitors and dispatch their HTTP checks.';

    public function handle(): int
    {
        // Capture one reference time; every claim compares against it so two
        // racing ticks read the same "due" boundary.
        $now = now();

        $due = Monitor::query()
            ->where('is_active', true)
            ->where('next_check_at', '<=', $now)
            ->orderBy('next_check_at')
            ->get(['id', 'interval_seconds', 'next_check_at']);

        $dispatched = 0;

        foreach ($due as $monitor) {
            // Atomic claim: the conditional UPDATE only advances next_check_at
            // while it is still <= now. The first tick wins (1 row affected) and
            // dispatches; a racing tick matches 0 rows and no-ops. No locks,
            // no cross-row transaction.
            $claimed = Monitor::query()
                ->whereKey($monitor->id)
                ->where('next_check_at', '<=', $now)
                ->update([
                    'next_check_at' => static::nextSlot($monitor->next_check_at, $monitor->interval_seconds, $now),
                    'updated_at' => $now,
                ]);

            if ($claimed === 1) {
                RunHttpCheck::dispatch($monitor->id);
                $dispatched++;
            }
        }

        Log::info('dispatch.completed', [
            'due' => $due->count(),
            'dispatched' => $dispatched,
        ]);

        return self::SUCCESS;
    }

    /**
     * The first slot on the monitor's own schedule that lies after $now.
     *
     * The schedule is anchored to the previous slot rather than to the moment
     * the tick happened to run. Stored timestamps have whole-second precision
     * and the scheduler tick starts a variable fraction of a second (sometimes
     * more) after the minute, so "now + interval" drifts later on every claim;
     * once a tick lands on the near side of that drifted boundary the monitor is
     * not due yet and its check slips by a whole minute. Stepping from the
     * previous slot keeps the cadence exact, and slots missed while the
     * scheduler was down are skipped rather than replayed back to back.
     */
    public static function nextSlot(CarbonInterface $previous, int $intervalSeconds, CarbonInterface $now): CarbonInterface
    {
        $interval = max(1, $intervalSeconds);
        $elapsed = max(0, $now->getTimestamp() - $previous->getTimestamp());
        $steps = intdiv($elapsed, $interval) + 1;

        return $previous->copy()->addSeconds($steps * $interval);
    }
}
