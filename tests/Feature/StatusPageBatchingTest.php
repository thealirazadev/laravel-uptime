<?php

use App\Models\CheckRollup;
use App\Models\Incident;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\MonitorGroup;
use App\Support\RollupStats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\get;

/** Seed a group with monitors that each have rollups in every window and an incident. */
function seedStatusGroup(string $slug, int $monitors): MonitorGroup
{
    $group = MonitorGroup::factory()->create(['slug' => $slug]);

    Monitor::factory()->up()->count($monitors)->create(['monitor_group_id' => $group->id])
        ->each(function (Monitor $monitor) {
            CheckRollup::factory()->for($monitor)->create([
                'period' => 'hour',
                'period_start' => now()->subHours(3)->startOfHour(),
                'checks_total' => 60,
                'checks_failed' => 1,
                'avg_response_time_ms' => 200,
            ]);
            CheckRollup::factory()->for($monitor)->create([
                'period' => 'day',
                'period_start' => now()->subDays(3)->startOfDay(),
                'checks_total' => 1440,
                'checks_failed' => 10,
            ]);
            Incident::factory()->for($monitor)->resolved()->create(['started_at' => now()->subDays(2)]);
        });

    MaintenanceWindow::factory()->active()->create()->groups()->attach($group->id);

    return $group;
}

function statusQueryCount(string $slug): int
{
    Cache::flush();
    DB::flushQueryLog();
    DB::enableQueryLog();

    get("/status/{$slug}/json")->assertOk();

    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('builds the status page with a fixed number of queries however many monitors it has', function () {
    seedStatusGroup('small', 1);
    seedStatusGroup('large', 15);

    $small = statusQueryCount('small');
    $large = statusQueryCount('large');

    expect($large)->toBe($small);
    // group, monitors, rollups, maintenance windows (+2 eager loads), incidents.
    expect($large)->toBeLessThanOrEqual(8);
});

it('reports the same figures as the per-monitor model methods', function () {
    $group = MonitorGroup::factory()->create(['slug' => 'figures']);
    $a = Monitor::factory()->up()->create(['name' => 'A', 'monitor_group_id' => $group->id]);
    $b = Monitor::factory()->up()->create(['name' => 'B', 'monitor_group_id' => $group->id]);

    // A: recent hourly data, an hourly row just outside the 24 h window, and
    // daily rows inside the week and only inside the month.
    CheckRollup::factory()->for($a)->create(['period' => 'hour', 'period_start' => now()->subHours(2)->startOfHour(), 'checks_total' => 60, 'checks_failed' => 3, 'avg_response_time_ms' => 150]);
    CheckRollup::factory()->for($a)->create(['period' => 'hour', 'period_start' => now()->subHours(5)->startOfHour(), 'checks_total' => 20, 'checks_failed' => 0, 'avg_response_time_ms' => 350]);
    CheckRollup::factory()->for($a)->create(['period' => 'hour', 'period_start' => now()->subHours(30)->startOfHour(), 'checks_total' => 60, 'checks_failed' => 60, 'avg_response_time_ms' => 9000]);
    CheckRollup::factory()->for($a)->create(['period' => 'day', 'period_start' => now()->subDays(2)->startOfDay(), 'checks_total' => 1000, 'checks_failed' => 5]);
    CheckRollup::factory()->for($a)->create(['period' => 'day', 'period_start' => now()->subDays(20)->startOfDay(), 'checks_total' => 1000, 'checks_failed' => 100]);
    CheckRollup::factory()->for($a)->create(['period' => 'day', 'period_start' => now()->subDays(40)->startOfDay(), 'checks_total' => 1000, 'checks_failed' => 1000]);

    // B: only old data, so its 24 h window is empty.
    CheckRollup::factory()->for($b)->create(['period' => 'day', 'period_start' => now()->subDays(10)->startOfDay(), 'checks_total' => 500, 'checks_failed' => 50]);

    $monitors = get('/status/figures/json')->assertOk()->json('data.monitors');

    foreach ([$a, $b] as $index => $monitor) {
        // JSON decodes 90.0 as 90, so compare by value rather than type.
        expect($monitors[$index]['uptime'])->toEqual([
            'day' => $monitor->uptimePercentage('day'),
            'week' => $monitor->uptimePercentage('week'),
            'month' => $monitor->uptimePercentage('month'),
        ]);
        expect($monitors[$index]['avg_response_time_ms']['day'])->toBe($monitor->avgResponseTimeDay());
    }

    // Spot-check the actual numbers, not just agreement.
    expect($monitors[0]['uptime'])->toEqual(['day' => 96.25, 'week' => 99.5, 'month' => 94.75]);
    expect($monitors[0]['avg_response_time_ms']['day'])->toBe(200);
    expect($monitors[1]['uptime'])->toEqual(['day' => null, 'week' => null, 'month' => 90.0]);
    expect($monitors[1]['avg_response_time_ms']['day'])->toBeNull();
});

it('marks exactly the monitors an active window covers, directly or by group', function () {
    $group = MonitorGroup::factory()->create();
    $other = MonitorGroup::factory()->create();
    $direct = Monitor::factory()->create(['monitor_group_id' => $group->id]);
    $viaGroup = Monitor::factory()->create(['monitor_group_id' => $other->id]);
    $scheduledOnly = Monitor::factory()->create(['monitor_group_id' => $group->id]);
    $ungrouped = Monitor::factory()->create(['monitor_group_id' => null]);

    MaintenanceWindow::factory()->active()->create()->monitors()->attach($direct->id);
    MaintenanceWindow::factory()->active()->create()->groups()->attach($other->id);
    MaintenanceWindow::factory()->upcoming()->create()->monitors()->attach($scheduledOnly->id);

    $monitors = Monitor::query()->whereKey([$direct->id, $viaGroup->id, $scheduledOnly->id, $ungrouped->id])->get();
    $covered = MaintenanceWindow::coveredMonitorIds($monitors);

    expect(array_keys($covered))->toEqualCanonicalizing([$direct->id, $viaGroup->id]);

    foreach ($monitors as $monitor) {
        expect(isset($covered[$monitor->id]))->toBe($monitor->isUnderMaintenance());
    }
});

it('covers nothing for an empty set of monitors', function () {
    MaintenanceWindow::factory()->active()->create();

    expect(MaintenanceWindow::coveredMonitorIds(Monitor::query()->whereKey([])->get()))->toBe([]);
});

it('rejects an unknown uptime window', function () {
    RollupStats::period('year');
})->throws(InvalidArgumentException::class);
