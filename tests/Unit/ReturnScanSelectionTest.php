<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class ReturnScanSelectionTest extends TestCase
{
    public function test_only_issued_items_scanned_or_explicitly_selected_will_be_submitted(): void
    {
        $scenario = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const ts = require('typescript');
const { parse, compileScript } = require('@vue/compiler-sfc');
const vue = require('vue');
const origin = 'https://studio.test';
globalThis.window = { location: { origin } };

function load(source, imports = {}) {
    const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } });
    const exports = {};
    new Function('exports', 'require', compiled.outputText)(exports, (name) => imports[name] ?? {});
    return exports;
}

const labelParser = load(fs.readFileSync('resources/js/components/scanning/parseScanLabel.ts', 'utf8'));
const filename = 'resources/js/components/reservations/ReservationReturnPanel.vue';
const { descriptor } = parse(fs.readFileSync(filename, 'utf8'), { filename });
const script = compileScript(descriptor, { id: 'return-panel' });
const panel = load(script.content, { vue, '@/components/scanning/parseScanLabel': labelParser }).default;
const id = (n) => String(n).padStart(26, '0');
const line = (n, status = 'issued') => ({
    id: n, equipment_item_id: id(n), status, source_kit_id: 'kit', source_kit: { id: 'kit', is_indivisible: true },
    equipment_item: { asset_tag: 'CAM-' + n, condition: 'good', current_location_id: 1 },
});
const props = vue.reactive({ reservation: { items: [line(1), line(2), line(3), line(4, 'returned')] }, initialEquipmentId: id(2) });
const state = panel.setup(props, { expose() {} });
const selected = () => props.reservation.items.filter((item) => state.selected[item.id]).map((item) => item.id);
const scan = (n, base = origin) => state.scanLabel(base + '/scan/equipment/' + id(n));
assert.deepEqual(selected(), [2]);
state.conditions[2] = 'damaged_usable';
scan(2);
assert.equal(state.selectedCount.value, 1);
scan(1);
assert.deepEqual(selected(), [1, 2]);
assert.equal(state.conditions[2], 'damaged_usable');
for (const invalid of [origin + '/scan/kits/' + id(3), origin + '/scan/equipment/' + id(4), 'https://elsewhere.test/scan/equipment/' + id(3), 'unknown']) {
    state.scanLabel(invalid);
    assert.equal(state.feedback.value.tone, 'error');
    assert.deepEqual(selected(), [1, 2]);
}
state.toggle(props.reservation.items[2], true);
assert.deepEqual(selected(), [1, 2, 3]);
const stale = panel.setup({ ...props, initialEquipmentId: id(4) }, { expose() {} });
assert.equal(stale.selectedCount.value, 0);
const manual = panel.setup({ ...props, initialEquipmentId: null }, { expose() {} });
assert.equal(manual.selectedCount.value, 3);
manual.startScanSelection();
assert.equal(manual.selectedCount.value, 0);
JS;

        $process = new Process(['node', '-e', $scenario], dirname(__DIR__, 2));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }
}
