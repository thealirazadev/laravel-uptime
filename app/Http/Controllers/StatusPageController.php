<?php

namespace App\Http\Controllers;

use App\Models\CheckRollup;
use App\Models\Incident;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\MonitorGroup;
use App\Support\RollupStats;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;

class StatusPageController extends Controller
{
    public function show(string $slug): View
    {
        $group = $this->findPublicGroup($slug);

        abort_if($group === null, 404);

        return view('status.show', ['status' => $this->cachedStatusData($group)]);
    }

    public function json(string $slug): JsonResponse
    {
        $group = $this->findPublicGroup($slug);

        if ($group === null) {
            // Identical body for unknown and non-public: existence is not leaked.
            return response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Status page not found.'],
            ], 404);
        }

        return response()->json(['data' => $this->cachedStatusData($group)]);
    }

    protected function findPublicGroup(string $slug): ?MonitorGroup
    {
        return MonitorGroup::query()->where('slug', $slug)->where('is_public', true)->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function cachedStatusData(MonitorGroup $group): array
    {
        // ~60 s cache shared by the HTML page and the JSON twin.
        return Cache::remember("status_page:{$group->id}", 60, fn () => $this->statusData($group));
    }

    /**
     * The status payload shared by the HTML page and the JSON twin, so both always
     * agree. No monitor URLs, operator identity, or raw error text is included.
     *
     * @return array<string, mixed>
     */
    protected function statusData(MonitorGroup $group): array
    {
        $generatedAt = now();

        $monitors = $group->monitors()->where('is_active', true)->orderBy('name')->get();

        // Everything per-monitor is loaded in batches up front, so the number of
        // queries is fixed no matter how many monitors the group has.
        $rollups = $this->rollupsByMonitor($monitors, $generatedAt);
        $maintenance = MaintenanceWindow::coveredMonitorIds($monitors, $generatedAt);

        return [
            'group' => ['name' => $group->name, 'slug' => $group->slug],
            'generated_at' => $generatedAt->toIso8601ZuluString(),
            'overall' => $this->overall($monitors),
            'monitors' => $monitors->map(function (Monitor $monitor) use ($rollups, $maintenance, $generatedAt) {
                $own = $rollups->get($monitor->id, collect());

                return [
                    'name' => $monitor->name,
                    'status' => $monitor->status,
                    'maintenance' => isset($maintenance[$monitor->id]),
                    'last_checked_at' => $monitor->last_checked_at?->toIso8601ZuluString(),
                    'uptime' => [
                        'day' => RollupStats::uptimePercentage(RollupStats::inWindow($own, 'day', $generatedAt)),
                        'week' => RollupStats::uptimePercentage(RollupStats::inWindow($own, 'week', $generatedAt)),
                        'month' => RollupStats::uptimePercentage(RollupStats::inWindow($own, 'month', $generatedAt)),
                    ],
                    'avg_response_time_ms' => [
                        'day' => RollupStats::averageResponseTime(RollupStats::inWindow($own, 'day', $generatedAt)),
                    ],
                ];
            })->values()->all(),
            'incidents' => $this->recentIncidents($monitors, $generatedAt),
        ];
    }

    /**
     * Every rollup any uptime window reads, for all monitors in one query
     * (hourly rows for the last day, daily rows for the last 30 days).
     *
     * @param  Collection<int, Monitor>  $monitors
     * @return SupportCollection<int, SupportCollection<int, CheckRollup>>
     */
    protected function rollupsByMonitor(Collection $monitors, Carbon $at): SupportCollection
    {
        if ($monitors->isEmpty()) {
            return collect();
        }

        return CheckRollup::query()
            ->whereIn('monitor_id', $monitors->modelKeys())
            ->where(function (Builder $query) use ($at) {
                foreach (array_keys(RollupStats::WINDOWS) as $window) {
                    $query->orWhere(fn (Builder $q) => $q
                        ->where('period', RollupStats::period($window))
                        ->where('period_start', '>=', RollupStats::since($window, $at)));
                }
            })
            ->get(['monitor_id', 'period', 'period_start', 'checks_total', 'checks_failed', 'avg_response_time_ms'])
            ->groupBy('monitor_id')
            ->map(fn ($rows) => $rows->toBase());
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     */
    protected function overall(Collection $monitors): string
    {
        if ($monitors->contains(fn (Monitor $monitor) => $monitor->status === 'down')) {
            return 'down';
        }

        if ($monitors->isNotEmpty() && $monitors->every(fn (Monitor $monitor) => $monitor->status === 'up')) {
            return 'operational';
        }

        return 'unknown';
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     * @return array<int, array<string, mixed>>
     */
    protected function recentIncidents(Collection $monitors, Carbon $generatedAt): array
    {
        $names = $monitors->pluck('name', 'id');

        return Incident::query()
            ->whereIn('monitor_id', $monitors->modelKeys())
            // An incident still open stays listed however long ago it began:
            // the monitor still reads down, and the page has to say why.
            ->where(fn (Builder $query) => $query
                ->where('started_at', '>=', $generatedAt->copy()->subDays(14))
                ->orWhereNull('closed_at'))
            ->get()
            // Open incidents first, then newest by start time.
            ->sortByDesc(fn (Incident $incident) => [
                $incident->closed_at === null ? 1 : 0,
                $incident->started_at->getTimestamp(),
            ])
            ->map(fn (Incident $incident) => [
                'monitor' => $names[$incident->monitor_id],
                'status' => $incident->closed_at === null ? 'open' : 'resolved',
                'started_at' => $incident->started_at->toIso8601ZuluString(),
                'closed_at' => $incident->closed_at?->toIso8601ZuluString(),
                'duration_seconds' => $incident->closed_at
                    ? $incident->started_at->diffInSeconds($incident->closed_at)
                    : $incident->started_at->diffInSeconds($generatedAt),
            ])
            ->values()
            ->all();
    }
}
