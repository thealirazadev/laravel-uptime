<?php

namespace App\Console\Commands;

use App\Models\Check;
use App\Models\CheckRollup;
use App\Models\Monitor;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PruneChecks extends Command
{
    protected $signature = 'uptime:prune';

    protected $description = 'Delete raw checks, stale rollups, old failed jobs and expired cache rows past their retention windows.';

    /**
     * Rows removed per DELETE statement. Each chunk is its own short statement,
     * so a large backlog (a first prune, or a shortened retention window) never
     * holds a table lock long enough to stall the workers writing checks.
     */
    public const CHUNK_SIZE = 1000;

    public function handle(FailedJobProviderInterface $failer): int
    {
        // Rollups run before this in the daily sequence, so pruned raw rows have
        // already been aggregated.
        //
        // Each cutoff is aligned to the bucket of the rollup built from that
        // table: raw checks go in whole hours and hourly rollups in whole days.
        // The rollups re-aggregate every bucket they still find source rows for,
        // so a cutoff in the middle of a bucket would leave it partly deleted and
        // the next run would overwrite a complete rollup with a partial one.
        $rawCutoff = now()->subDays(config('uptime.raw_retention_days'))->startOfHour();
        $hourlyCutoff = now()->subDays(config('uptime.hourly_retention_days'))->startOfDay();
        $dailyCutoff = now()->subDays(config('uptime.daily_retention_days'));

        $raw = $hourly = $daily = 0;

        // Going monitor by monitor keeps every chunk on the (monitor_id, ...)
        // indexes instead of scanning the whole table once per chunk.
        foreach (Monitor::query()->orderBy('id')->pluck('id') as $monitorId) {
            $raw += $this->deleteInChunks(Check::query()
                ->where('monitor_id', $monitorId)
                ->where('checked_at', '<', $rawCutoff));

            $hourly += $this->deleteInChunks(CheckRollup::query()
                ->where('monitor_id', $monitorId)
                ->where('period', 'hour')
                ->where('period_start', '<', $hourlyCutoff));

            $daily += $this->deleteInChunks(CheckRollup::query()
                ->where('monitor_id', $monitorId)
                ->where('period', 'day')
                ->where('period_start', '<', $dailyCutoff));
        }

        // Failed jobs are almost all undeliverable alerts, which are already
        // recorded as alert_failed incident events. The provider deletes in
        // chunks of its own.
        $failedJobs = $failer instanceof PrunableFailedJobProvider
            ? $failer->prune(now()->subDays(config('uptime.failed_job_retention_days')))
            : 0;

        $cache = $this->pruneExpiredCacheRows();

        Log::info('prune.completed', [
            'raw' => $raw,
            'hourly' => $hourly,
            'daily' => $daily,
            'failed_jobs' => $failedJobs,
            'cache' => $cache,
        ]);

        return self::SUCCESS;
    }

    /**
     * The database cache store removes an expired row only when that exact key
     * is read again. Keys that are never read again, such as the per-client rate
     * limiter counters behind the public status page and login form, would
     * otherwise pile up in the cache table forever.
     */
    protected function pruneExpiredCacheRows(): int
    {
        $deleted = 0;

        foreach (config('cache.stores', []) as $name => $config) {
            if (($config['driver'] ?? null) !== 'database') {
                continue;
            }

            $store = Cache::store($name)->getStore();

            if (! $store instanceof DatabaseStore) {
                continue;
            }

            $deleted += $this->deleteInChunks($store->getConnection()
                ->table($config['table'] ?? 'cache')
                ->where('expiration', '<=', now()->getTimestamp()));
        }

        return $deleted;
    }

    /**
     * Delete the rows matching $query in fixed-size chunks; returns the total.
     *
     * @param  EloquentBuilder<covariant \Illuminate\Database\Eloquent\Model>|QueryBuilder  $query
     */
    protected function deleteInChunks(EloquentBuilder|QueryBuilder $query): int
    {
        $total = 0;

        do {
            $deleted = (clone $query)->limit(self::CHUNK_SIZE)->delete();
            $total += $deleted;
        } while ($deleted === self::CHUNK_SIZE);

        return $total;
    }
}
