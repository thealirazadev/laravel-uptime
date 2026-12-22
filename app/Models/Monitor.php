<?php

namespace App\Models;

use App\Jobs\SendAlert;
use App\Support\Alerts\AlertPayload;
use App\Support\CheckOutcome;
use App\Support\RollupStats;
use Carbon\CarbonInterface;
use Database\Factories\MonitorFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Monitor extends Model
{
    /** @use HasFactory<MonitorFactory> */
    use HasFactory;

    /** Allowed check intervals in seconds; the only values the form accepts. */
    public const INTERVALS = [60, 300, 900, 1800, 3600];

    /**
     * Upper bound on a monitor's per-request timeout (seconds). The create/edit
     * form validates against it, and RunHttpCheck relies on it to size the
     * overlap lock so a slow check can never outlast that lock.
     */
    public const MAX_TIMEOUT_SECONDS = 30;

    /** Maximum redirects a single HTTP check follows before it fails. */
    public const MAX_REDIRECTS = 5;

    /**
     * Interval values mapped to human labels for the monitor form.
     *
     * @return array<int, string>
     */
    public static function intervalOptions(): array
    {
        return [
            60 => 'Every minute',
            300 => 'Every 5 minutes',
            900 => 'Every 15 minutes',
            1800 => 'Every 30 minutes',
            3600 => 'Every 60 minutes',
        ];
    }

    protected $fillable = [
        'monitor_group_id',
        'name',
        'url',
        'interval_seconds',
        'timeout_seconds',
        'expected_status',
        'expected_keyword',
        'confirmation_threshold',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'interval_seconds' => 'integer',
            'timeout_seconds' => 'integer',
            'expected_status' => 'integer',
            'confirmation_threshold' => 'integer',
            'is_active' => 'boolean',
            'consecutive_failures' => 'integer',
            'consecutive_successes' => 'integer',
            'ssl_notified_days' => 'integer',
            'first_failed_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'next_check_at' => 'datetime',
            'ssl_expires_at' => 'datetime',
            'ssl_checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MonitorGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(MonitorGroup::class, 'monitor_group_id');
    }

    /**
     * @return HasMany<Check, $this>
     */
    public function checks(): HasMany
    {
        return $this->hasMany(Check::class);
    }

    /**
     * @return HasMany<CheckRollup, $this>
     */
    public function rollups(): HasMany
    {
        return $this->hasMany(CheckRollup::class);
    }

    /**
     * @return HasMany<Incident, $this>
     */
    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /**
     * @return BelongsToMany<AlertChannel, $this>
     */
    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(AlertChannel::class, 'alert_channel_monitor');
    }

    /**
     * @return BelongsToMany<MaintenanceWindow, $this>
     */
    public function maintenanceWindows(): BelongsToMany
    {
        return $this->belongsToMany(MaintenanceWindow::class, 'maintenance_window_monitor');
    }

    /**
     * Enabled channels attached to this monitor: the exact set an alert fans out to.
     *
     * @return Collection<int, AlertChannel>
     */
    public function enabledChannels(): Collection
    {
        return $this->channels()->where('is_enabled', true)->get();
    }

    /** The currently open incident for this monitor, if any. */
    public function openIncident(): ?Incident
    {
        return $this->incidents()->whereNull('closed_at')->latest('started_at')->first();
    }

    /**
     * True when an active maintenance window covers this monitor at the given
     * instant (default now), either targeting the monitor directly or its group.
     * Drives the alert/incident suppression and the status-page indicator.
     */
    public function isUnderMaintenance(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return MaintenanceWindow::active($at)
            ->where(function (Builder $query) {
                $query->whereHas('monitors', fn (Builder $q) => $q->whereKey($this->getKey()));

                if ($this->monitor_group_id !== null) {
                    $query->orWhereHas('groups', fn (Builder $q) => $q->whereKey($this->monitor_group_id));
                }
            })
            ->exists();
    }

    public function isHttps(): bool
    {
        return str_starts_with(strtolower($this->url), 'https://');
    }

    /**
     * Uptime percentage over a window, derived from rollups (never raw scans).
     * Returns null when the window has no rollup data yet.
     */
    public function uptimePercentage(string $window): ?float
    {
        return RollupStats::uptimePercentage($this->rollupsForWindow($window));
    }

    /** Average response time over the last 24 h from hourly rollups, or null. */
    public function avgResponseTimeDay(): ?int
    {
        return RollupStats::averageResponseTime($this->rollupsForWindow('day'));
    }

    /**
     * @return Collection<int, CheckRollup>
     */
    protected function rollupsForWindow(string $window): Collection
    {
        return $this->rollups()
            ->where('period', RollupStats::period($window))
            ->where('period_start', '>=', RollupStats::since($window, now()))
            ->get(['checks_total', 'checks_failed', 'avg_response_time_ms']);
    }

    /**
     * Keep scheduling and SSL state consistent with an operator's edit. Call
     * after filling the new settings and before saving.
     *
     * - A new URL is a new target: the stored certificate expiry and its warning
     *   watermark belong to the old host, so they are cleared (otherwise the
     *   old certificate's watermark can suppress warnings for the new one), and
     *   the monitor is checked on the next tick.
     * - A new interval takes effect from the last check rather than after the
     *   already-scheduled one, so shortening it from an hour to a minute does
     *   not leave the monitor unchecked for up to an hour.
     * - A new URL, or resuming a paused monitor, starts the confirmation
     *   streaks over. Failures counted against the old target, or before a
     *   pause that may have lasted weeks, are not evidence about the next
     *   check: kept, one new failure could confirm an outage at once and date
     *   its incident from the stale first failure. Status and any open
     *   incident are left alone; the next streak decides them.
     */
    public function applySettingsChanges(): void
    {
        $resumed = $this->isDirty('is_active') && $this->is_active && ! $this->getOriginal('is_active');

        if ($resumed || $this->isDirty('url')) {
            $this->consecutive_failures = 0;
            $this->consecutive_successes = 0;
            $this->first_failed_at = null;
        }

        if ($this->isDirty('url')) {
            $this->ssl_expires_at = null;
            $this->ssl_checked_at = null;
            $this->ssl_notified_days = null;
            $this->next_check_at = now();

            return;
        }

        if ($this->isDirty('interval_seconds') && $this->last_checked_at !== null) {
            $next = $this->last_checked_at->copy()->addSeconds($this->interval_seconds);
            $this->next_check_at = $next->isPast() ? now() : $next;
        }
    }

    /**
     * The confirmation-threshold state machine. Called once per completed check,
     * inside the per-monitor overlap lock, so counters never interleave.
     *
     * Counters are mutually resetting; status flips only when a streak reaches the
     * confirmation threshold. up|unknown -> down and (down|unknown) -> up are the
     * only transitions, and unknown -> up is silent (no incident, no alert).
     */
    public function applyCheckResult(CheckOutcome $outcome): void
    {
        $this->last_checked_at = now();

        // During an active maintenance window the check is still recorded and the
        // counters still advance, but no up/down transition runs: no incident opens
        // or closes and no alert fires. An already-open incident is left untouched.
        // When the window ends the next qualifying check resumes normal transitions.
        $suppressed = $this->isUnderMaintenance();

        if ($outcome->ok) {
            // Saturate at the threshold: past it the counter has no effect on any
            // transition, and letting it grow unbounded would overflow the
            // unsignedSmallInteger column on a long-lived healthy monitor.
            if ($this->consecutive_successes < $this->confirmation_threshold) {
                $this->consecutive_successes++;
            }
            $this->consecutive_failures = 0;
            $this->first_failed_at = null;
            $this->last_error = null;

            if (! $suppressed && $this->status !== 'up' && $this->consecutive_successes >= $this->confirmation_threshold) {
                $wasDown = $this->status === 'down';
                $this->status = 'up';

                // down -> up closes the incident; unknown -> up is silent.
                if ($wasDown) {
                    $this->save();
                    $this->closeIncident();

                    return;
                }
            }
        } else {
            // Saturate at the threshold, as above, so a monitor that stays down
            // cannot overflow the counter column.
            if ($this->consecutive_failures < $this->confirmation_threshold) {
                $this->consecutive_failures++;
            }
            $this->consecutive_successes = 0;
            $this->last_error = $outcome->error;

            // Remember when the failing streak began; this becomes the
            // incident's started_at, not the moment it was confirmed. A failure
            // inside a maintenance window does not start the clock: that
            // downtime was planned, and the counters saturate through the
            // window, so otherwise an overrun opened an incident dated from
            // the start of the window. An outage that began before the window
            // keeps its start.
            if ($this->first_failed_at === null && ! $suppressed) {
                $this->first_failed_at = now();
            }

            if (! $suppressed && $this->status !== 'down' && $this->consecutive_failures >= $this->confirmation_threshold) {
                $this->status = 'down';
                $this->save();
                $this->openIncidentRecord();

                return;
            }
        }

        $this->save();
    }

    /**
     * Apply a finished probe to this monitor's current row instead of the copy
     * the probe started from. A check or certificate read can take minutes, and
     * in that time the operator may pause, delete or re-point the monitor; a
     * result computed for that stale copy must not open an incident, send an
     * alert or overwrite newer state.
     *
     * The row is re-read under a row lock for the length of a transaction, so a
     * pause that lands while the result is being applied waits for it rather
     * than racing it. The callback runs only when the row still exists, is still
     * active and still has the probed copy's value for every attribute in
     * $unchanged (by default the URL; an HTTP check also passes the expected
     * status and keyword, since its verdict was judged against them). Returns
     * the current monitor after the callback ran, or null when the result was
     * discarded.
     *
     * @param  callable(self): void  $apply
     * @param  list<string>  $unchanged
     */
    public function applyToCurrent(callable $apply, array $unchanged = ['url']): ?self
    {
        return DB::transaction(function () use ($apply, $unchanged): ?self {
            /** @var self|null $current */
            $current = static::query()->lockForUpdate()->find($this->getKey());

            if ($current === null || ! $current->is_active) {
                return null;
            }

            foreach ($unchanged as $attribute) {
                if ($current->getAttribute($attribute) !== $this->getAttribute($attribute)) {
                    return null;
                }
            }

            $apply($current);

            return $current;
        });
    }

    /** Open the single incident for the current down transition and log it. */
    protected function openIncidentRecord(): void
    {
        Log::warning('monitor.down', ['monitor_id' => $this->id]);

        $incident = $this->incidents()->create([
            'started_at' => $this->first_failed_at ?? now(),
            'summary' => $this->last_error,
        ]);
        $incident->recordEvent('opened', 'Incident opened: '.($this->last_error ?? 'check failed').'.');

        Log::warning('incident.opened', [
            'monitor_id' => $this->id,
            'incident_id' => $incident->id,
        ]);

        // The only place open alerts fire: dedup is structural, not a flag. The
        // alerts go out only once the incident is committed, so a rolled-back
        // result never notifies anyone.
        foreach ($this->enabledChannels() as $channel) {
            SendAlert::dispatch($channel->id, AlertPayload::incidentOpened($this, $incident), $incident->id)
                ->afterCommit();
        }
    }

    /** Whole days from now until the given expiry; negative once expired. */
    public static function sslDaysLeft(CarbonInterface $expiresAt): int
    {
        return (int) floor(($expiresAt->getTimestamp() - now()->getTimestamp()) / 86400);
    }

    /**
     * SSL warning threshold logic. Stores the expiry and returns the threshold to
     * warn at (30/14/7/0), or null when no new warning is due. Monotonic: one
     * warning per threshold per certificate; a later expiry (renewal) re-arms.
     */
    public function applySslResult(CarbonInterface $expiresAt): ?int
    {
        $this->ssl_checked_at = now();

        // A renewal (expiry moved later than what we recorded) resets the watermark.
        if ($this->ssl_expires_at !== null && $expiresAt->greaterThan($this->ssl_expires_at)) {
            $this->ssl_notified_days = null;
        }

        $this->ssl_expires_at = $expiresAt;

        $daysLeft = static::sslDaysLeft($expiresAt);

        // Ascending thresholds including the implicit expiry threshold 0.
        $thresholds = collect(config('uptime.ssl_warn_days'))
            ->push(0)
            ->unique()
            ->sort()
            ->values();

        // Smallest threshold the certificate has crossed into.
        $crossed = $thresholds->first(fn (int $t) => $daysLeft <= $t);

        // Warn only when moving into a tighter (smaller) threshold than last time.
        if ($crossed !== null && ($this->ssl_notified_days === null || $this->ssl_notified_days > $crossed)) {
            $this->ssl_notified_days = $crossed;
            $this->save();

            return $crossed;
        }

        $this->save();

        return null;
    }

    /** Close the open incident on recovery and log it. */
    protected function closeIncident(): void
    {
        Log::info('monitor.up', ['monitor_id' => $this->id]);

        $incident = $this->openIncident();

        if ($incident === null) {
            return;
        }

        $incident->closed_at = now();
        $incident->save();
        $incident->recordEvent('closed', 'Monitor recovered.');

        Log::info('incident.closed', [
            'monitor_id' => $this->id,
            'incident_id' => $incident->id,
        ]);

        // The only place recovery alerts fire.
        foreach ($this->enabledChannels() as $channel) {
            SendAlert::dispatch($channel->id, AlertPayload::incidentClosed($this, $incident), $incident->id)
                ->afterCommit();
        }
    }
}
