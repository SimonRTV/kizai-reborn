<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class TimelineComponentTest extends TestCase
{
    private const LOADER = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');
function load(file) {
    const compiled = ts.transpileModule(fs.readFileSync(file, 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: 'ES2022' } }).outputText;
    const moduleExports = {};
    new Function('require', 'exports', compiled)((name) => {
        if (name.startsWith('@/actions/')) return { show: (id) => ({ url: `/reservations/${id}` }) };
        if (name.startsWith('@/components/')) return load(`resources/js/${name.slice(2)}.ts`);
        if (name.startsWith('./')) return load(path.join(path.dirname(file), `${name}.ts`));
        return {};
    }, moduleExports);
    return moduleExports;
}
const scale = load('resources/js/components/timeline/timelineScale.ts');
const planning = load('resources/js/components/planning/planningLayout.ts');
JS;

    public function test_the_scale_zoom_and_domain_of_the_timeline(): void
    {
        $this->runScript(<<<'JS'
assert.equal(scale.clampVisibleDays(1), 3);
assert.equal(scale.clampVisibleDays(9000), 366);
assert.equal(scale.matchingPreset(43), '6w');
assert.equal(Math.round(scale.sliderToZoom(scale.zoomToSlider(42))), 42);
assert.equal(scale.isoWeek('2027-01-01'), 53);
// The same moment stays under the pointer.
assert.equal((scale.anchoredScroll(100, 50, 10, 20) + 50) / 20, 15);
const domain = scale.timelineDomain('2026-10-21');
for (const width of [96, 160, 176, 320, 400, 528]) {
    const hours = scale.timelineAxis('2026-10-19', scale.axisTier(width), 0, 3, '2026-10-21');
    assert.equal(hours.scale, 'hours');
    assert.ok(hours.bottom.every((hour) => hour.span * width >= 22), `Hour labels fit at ${width}px a day`);
}
assert.deepEqual(
    scale.eventsExtent([
        { start: '2026-10-01', last: '2027-02-01', openEnded: true },
        { start: '2026-10-05', last: '2026-10-09' },
    ]),
    { from: '2026-10-01', until: '2026-10-09' },
    'What has no known end does not stretch the fitted view',
);
assert.equal(new Date(`${domain.start}T00:00:00Z`).getUTCDay(), 1, 'The domain starts on a Monday');
assert.deepEqual(
    scale.unloadedBands('2026-10-05', { from: '2026-10-12', until: '2026-10-18' }, 0, 21),
    [{ offset: 0, span: 7 }, { offset: 14, span: 7 }],
);
const days = scale.timelineAxis('2026-10-05', 24, 0, 6, '2026-10-06');
assert.equal(days.scale, 'days');
assert.equal(days.bottom[1].isCurrent, true);
assert.deepEqual(scale.timelineEntries([
    { key: 'a', groupKey: 'x', groupLabel: 'X', height: 48 },
    { key: 'b', groupKey: 'x', groupLabel: 'X', height: 48 },
], ['x'], 30).map((entry) => entry.key), ['group:x'], 'A collapsed group hides its rows');
JS);
    }

    public function test_two_lanes_mean_an_overlap_and_titles_only_use_free_room(): void
    {
        $this->runScript(<<<'JS'
const bar = (id, offset, span) => ({ event: { id }, offset, span, startsBefore: false, endsAfter: false });
const sameDay = scale.layoutLanes([bar('afternoon', 3.6, 0.2), bar('morning', 3.375, 0.225)], () => 2);
assert.equal(sameDay.lanes, 1, 'Two bookings of a day that follow each other share a lane');
assert.ok(Math.abs(sameDay.bars[0].reserved - 0.225) < 1e-9, 'A title never runs over the next bar');
assert.equal(sameDay.bars[1].reserved, 2.2);
assert.equal(scale.labelPlacement('Un titre plutôt long', 100, 130), 'inside', 'A wide bar keeps its title');
assert.equal(scale.labelPlacement('Un titre plutôt long', 10, 130), 'after');
const overlap = scale.layoutLanes([bar('a', 1, 3), bar('b', 2, 1), bar('c', 4, 1)], () => 0);
assert.equal(overlap.lanes, 2);
assert.deepEqual(overlap.bars.map(({ event, lane }) => [event.id, lane]), [['a', 0], ['c', 0], ['b', 1]]);
assert.deepEqual(scale.layoutLanes([], () => 0), { bars: [], lanes: 1 }, 'A free row keeps a lane');
JS);
    }

    public function test_planning_bars_keep_the_station_days_the_server_counted(): void
    {
        $this->runScript(<<<'JS'
const bar = (values) => ({
    id: 'r1', row_id: 'cam', reservation_id: '7', title: 'Tournage', status: 'approved', kind: 'reservation',
    starts_at: '2026-10-21T22:30:00Z', ends_at: '2026-10-22T22:00:00Z', booked_ends_at: null, can_view_details: true,
    responsible: 'Ana', production: null, vehicle: null, open_ended: false,
    offset_start: 3.0208, offset_end: 4, clipped_start: false, clipped_end: false, ...values,
});
const bars = [
    bar({}),
    bar({ id: 'r2', kind: 'overdue', can_view_details: false, offset_start: 0, offset_end: 2.4, clipped_start: true }),
];
const events = planning.planningEvents(bars, '2026-10-19', 'Europe/Zurich');
// 00:30 to midnight in Zurich is one day, whatever the UTC dates say.
assert.deepEqual([events[0].start, events[0].last], ['2026-10-22', '2026-10-22']);
assert.equal(events[0].href, '/reservations/7');
assert.equal(events[1].family, 'overdue');
assert.equal(events[1].href, undefined, 'Someone else’s reservation is not a link');
const rows = planning.planningTimelineRows(
    [
        { id: 'cam', label: 'Caméra', code: 'CAM', sublabel: 'Image', group: 'Image', href: null, band: null },
        { id: 'free', label: 'Libre', code: null, sublabel: 'Sans dotation', group: null, href: null, band: { offset_start: 1, offset_end: 4 } },
    ],
    bars, events, '2026-10-19', { start: '2026-10-12', days: 100, labelDays: () => 0 },
);
assert.deepEqual(rows[0].bars.map(({ event, offset }) => [event.id, offset]), [['r2', 7], ['r1', 10.0208]]);
assert.equal(rows[0].bars[0].startsBefore, true);
assert.equal(rows[0].sublabel, null);
assert.deepEqual(rows[1].band, { offset: 8, span: 3 });
assert.deepEqual([rows[1].bars, rows[1].lanes], [[], 1], 'A free resource stays on the planning');
JS);
    }

    public function test_the_planning_loads_the_days_in_sight_and_keeps_the_ones_it_has(): void
    {
        $this->runScript(<<<'JS'
const loaded = { from: '2026-09-21', until: '2027-01-24' };
assert.equal(planning.windowToLoad(loaded, { from: '2026-10-12', until: '2026-11-22' }), null);
assert.deepEqual(
    planning.windowToLoad(loaded, { from: '2027-01-11', until: '2027-02-21' }),
    { from: '2026-09-21', days: 210 },
);
assert.deepEqual(
    planning.windowToLoad(loaded, { from: '2030-01-01', until: '2030-02-11' }),
    { from: '2029-12-04', days: 126 },
    'Too far for one window: only what surrounds the view',
);
const year = planning.windowToLoad(loaded, { from: '2028-01-01', until: '2028-12-31' });
assert.ok(year.days <= planning.maxWindowDays, 'A whole year on screen fits in a window');
JS);
    }

    private function runScript(string $script): void
    {
        $process = new Process(['node', '-e', self::LOADER."\n".$script], base_path());
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }
}
