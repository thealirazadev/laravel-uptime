<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\MaintenanceWindowFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MaintenanceWindow extends Model
{
    /** @use HasFactory<MaintenanceWindowFactory> */
    use HasFactory;

    protected $fillable = [
        'title',
        'starts_at',
        'ends_at',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsToMany<Monitor, $this>
     */
    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'maintenance_window_monitor');
    }

    /**
     * @return BelongsToMany<MonitorGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(MonitorGroup::class, 'maintenance_window_monitor_group');
    }

    /**
     * Windows whose bounds contain the given instant (default now). Bounds are
     * inclusive so a window that begins exactly now already suppresses.
     *
     * @param  Builder<MaintenanceWindow>  $query
     * @return Builder<MaintenanceWindow>
     */
    public function scopeActive(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('starts_at', '<=', $at)->where('ends_at', '>=', $at);
    }

    /**
     * Ids of the given monitors that an active window covers at the given
     * instant, directly or through their group, keyed by id. The batch
     * counterpart of Monitor::isUnderMaintenance, for pages that report many
     * monitors at once: a fixed number of queries however many monitors.
     *
     * @param  EloquentCollection<int, Monitor>  $monitors
     * @return array<int, true>
     */
    public static function coveredMonitorIds(EloquentCollection $monitors, ?CarbonInterface $at = null): array
    {
        $monitorIds = $monitors->modelKeys();

        if ($monitorIds === []) {
            return [];
        }

        $groupIds = $monitors->pluck('monitor_group_id')->filter()->unique()->values()->all();

        $windows = static::query()
            ->active($at)
            ->with([
                'monitors' => fn (BelongsToMany $query) => $query->whereKey($monitorIds)->select('monitors.id'),
                'groups' => fn (BelongsToMany $query) => $query->whereKey($groupIds)->select('monitor_groups.id'),
            ])
            ->get();

        $direct = $windows->flatMap->monitors->pluck('id')->all();
        $groups = array_flip($windows->flatMap->groups->pluck('id')->all());

        $covered = array_fill_keys($direct, true);

        foreach ($monitors as $monitor) {
            if ($monitor->monitor_group_id !== null && isset($groups[$monitor->monitor_group_id])) {
                $covered[$monitor->getKey()] = true;
            }
        }

        return $covered;
    }

    public function isActive(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->starts_at->lessThanOrEqualTo($at) && $this->ends_at->greaterThanOrEqualTo($at);
    }

    /** Lifecycle label for the admin list: scheduled, active, or ended. */
    public function state(?CarbonInterface $at = null): string
    {
        $at ??= now();

        return match (true) {
            $this->starts_at->greaterThan($at) => 'scheduled',
            $this->ends_at->lessThan($at) => 'ended',
            default => 'active',
        };
    }
}
