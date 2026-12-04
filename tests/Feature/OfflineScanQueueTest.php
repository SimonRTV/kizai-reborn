<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class OfflineScanQueueTest extends TestCase
{
    private function runQueueScript(string $scenario): Process
    {
        $harness = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const ts = require('typescript');
const vue = require('vue');
const source = fs.readFileSync('resources/js/composables/useOfflineScanQueue.ts', 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;

let mountedHooks = [];
let unmountHooks = [];
const pageUser = { id: 7 };
const stubs = {
    vue: { ...vue, onMounted: (hook) => mountedHooks.push(hook), onBeforeUnmount: (hook) => unmountHooks.push(hook) },
    '@inertiajs/vue3': { usePage: () => ({ props: { auth: { user: pageUser } } }) },
};
const moduleExports = {};
new Function('require', 'exports', compiled)((name) => stubs[name] ?? require(name), moduleExports);
const { useOfflineScanQueue, offlineScanStorageKey } = moduleExports;

const store = new Map();
globalThis.localStorage = {
    getItem: (key) => (store.has(key) ? store.get(key) : null),
    setItem: (key, value) => store.set(key, String(value)),
    removeItem: (key) => store.delete(key),
};
const network = { onLine: true };
Object.defineProperty(globalThis, 'navigator', { value: network, configurable: true, writable: true });
const listeners = {};
globalThis.window = {
    addEventListener: (type, listener) => { (listeners[type] ??= new Set()).add(listener); },
    removeEventListener: (type, listener) => listeners[type]?.delete(listener),
};
const goOnline = async () => {
    network.onLine = true;
    await Promise.all([...(listeners.online ?? [])].map((listener) => listener()));
};
function mount(scope, submit, userId) {
    mountedHooks = [];
    unmountHooks = [];
    const queue = useOfflineScanQueue(scope, submit, userId);
    mountedHooks.forEach((hook) => hook());
    return queue;
}
const unmount = () => unmountHooks.forEach((hook) => hook());
const stored = (key) => JSON.parse(store.get(key) ?? 'null');

(async () => {
__SCENARIO__
})().catch((error) => { console.error(error); process.exit(1); });
JS;

        $process = new Process(['node', '-e', str_replace('__SCENARIO__', $scenario, $harness)], base_path());
        $process->setTimeout(30);
        $process->run();

        return $process;
    }

    private function assertScenarioPasses(string $scenario, string $marker): void
    {
        $process = $this->runQueueScript($scenario."\nconsole.log('".$marker."');");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertStringContainsString($marker, $process->getOutput());
    }

    public function test_offline_scans_are_staged_deduplicated_and_stored_under_a_user_scoped_key(): void
    {
        $this->assertScenarioPasses(<<<'JS'
const submitted = [];
const queue = mount('audit:01ABC', async (code) => { submitted.push(code); });
assert.equal(queue.storageKey, 'kizai.offline-scans.7.audit:01ABC', 'The key defaults to the authenticated user');
assert.equal(offlineScanStorageKey(12, 'packing:9'), 'kizai.offline-scans.12.packing:9');

network.onLine = false;
assert.equal(await queue.stageOrSubmit('CAM-001'), 'staged');
assert.equal(await queue.stageOrSubmit('CAM-002'), 'staged');
assert.equal(await queue.stageOrSubmit('CAM-001'), 'staged');
assert.deepEqual(queue.pendingCodes.value, ['CAM-001', 'CAM-002'], 'Duplicate codes are queued once');
assert.deepEqual(stored('kizai.offline-scans.7.audit:01ABC'), ['CAM-001', 'CAM-002']);
assert.deepEqual(submitted, [], 'Nothing is sent while offline');
assert.equal(store.has('kizai:inventory-audit:01ABC'), false, 'The legacy unscoped key is never written');

const otherUser = mount('audit:01ABC', async () => {}, 99);
assert.deepEqual(otherUser.pendingCodes.value, [], 'Another user on the same device does not see the queue');

const remounted = mount('audit:01ABC', async () => {});
assert.deepEqual(remounted.pendingCodes.value, ['CAM-001', 'CAM-002'], 'The queue survives a reload');

store.set('kizai.offline-scans.7.audit:corrupt', JSON.stringify(['A', 3, null, 'B']));
assert.deepEqual(mount('audit:corrupt', async () => {}).pendingCodes.value, ['A', 'B'], 'Only string codes are loaded');
store.set('kizai.offline-scans.7.audit:invalid', '{not json');
assert.deepEqual(mount('audit:invalid', async () => {}).pendingCodes.value, [], 'Unreadable storage falls back to an empty queue');
JS, 'Offline staging passed');
    }

    public function test_pending_scans_replay_in_order_when_the_connection_returns(): void
    {
        $this->assertScenarioPasses(<<<'JS'
const submitted = [];
network.onLine = false;
const queue = mount('packing:01RES', async (code) => { submitted.push(code); }, 5);
await queue.stageOrSubmit('CAM-001');
await queue.stageOrSubmit('LNS-002');
await queue.stageOrSubmit('AUD-003');

await goOnline();
assert.deepEqual(submitted, ['CAM-001', 'LNS-002', 'AUD-003'], 'Codes replay first-in, first-out');
assert.deepEqual(queue.pendingCodes.value, []);
assert.deepEqual(stored('kizai.offline-scans.5.packing:01RES'), []);
assert.equal(queue.syncing.value, false);
assert.equal(queue.syncError.value, null);

assert.equal(await queue.stageOrSubmit('CAM-004'), 'submitted', 'Online scans are sent immediately');
assert.deepEqual(submitted.at(-1), 'CAM-004');

unmount();
assert.equal(listeners.online.size, 0, 'The online listener is removed on unmount');

store.set('kizai.offline-scans.5.packing:boot', JSON.stringify(['X-1', 'X-2']));
const replayed = [];
mount('packing:boot', async (code) => { replayed.push(code); }, 5);
await new Promise((resolve) => setTimeout(resolve, 0));
assert.deepEqual(replayed, ['X-1', 'X-2'], 'A stored queue replays on mount when online');
JS, 'Replay passed');
    }

    public function test_a_failing_scan_stops_the_replay_and_stays_at_the_head_of_the_queue(): void
    {
        $this->assertScenarioPasses(<<<'JS'
const submitted = [];
network.onLine = false;
const queue = mount('audit:01FAIL', async (code) => {
    if (code === 'BAD-1') { throw new Error('422'); }
    submitted.push(code);
}, 3);
await queue.stageOrSubmit('BAD-1');
await queue.stageOrSubmit('CAM-002');

await goOnline();
assert.deepEqual(submitted, [], 'Replay stops at the first failure');
assert.deepEqual(queue.pendingCodes.value, ['BAD-1', 'CAM-002']);
assert.equal(queue.syncError.value, 'La synchronisation est interrompue. Vérifiez le premier scan en attente.');
assert.equal(queue.syncing.value, false);

queue.removePending(0);
assert.deepEqual(stored('kizai.offline-scans.3.audit:01FAIL'), ['CAM-002'], 'Removing a scan persists the queue');
await queue.syncPending();
assert.deepEqual(submitted, ['CAM-002']);
assert.deepEqual(queue.pendingCodes.value, []);

await assert.rejects(queue.stageOrSubmit('BAD-1'), /422/, 'Online validation errors propagate to the caller');
assert.deepEqual(queue.pendingCodes.value, [], 'A rejected online scan is not queued');

const dropping = mount('audit:01DROP', async () => { network.onLine = false; throw new Error('network'); }, 3);
network.onLine = true;
assert.equal(await dropping.stageOrSubmit('CAM-009'), 'staged', 'A scan interrupted by a lost connection is staged');
assert.deepEqual(dropping.pendingCodes.value, ['CAM-009']);

globalThis.localStorage.setItem = () => { throw new Error('quota'); };
network.onLine = false;
await dropping.stageOrSubmit('CAM-010');
assert.equal(dropping.syncError.value, 'Cet appareil ne permet pas de conserver les scans hors ligne.');
JS, 'Failure handling passed');
    }
}
