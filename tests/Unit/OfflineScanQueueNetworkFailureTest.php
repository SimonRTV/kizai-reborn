<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs `useOfflineScanQueue` in Node for the cases where the browser still reports being online
 * although requests no longer reach the server (dead Wi-Fi, weak coverage in a van).
 */
class OfflineScanQueueNetworkFailureTest extends TestCase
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
const stubs = {
    vue: { ...vue, onMounted: (hook) => mountedHooks.push(hook), onBeforeUnmount: () => {} },
    '@inertiajs/vue3': { usePage: () => ({ props: { auth: { user: { id: 7 } } } }) },
};
const moduleExports = {};
new Function('require', 'exports', compiled)((name) => stubs[name] ?? require(name), moduleExports);
const { useOfflineScanQueue, isScanNetworkFailure } = moduleExports;

const store = new Map();
globalThis.localStorage = {
    getItem: (key) => (store.has(key) ? store.get(key) : null),
    setItem: (key, value) => store.set(key, String(value)),
    removeItem: (key) => store.delete(key),
};
const network = { onLine: true };
Object.defineProperty(globalThis, 'navigator', { value: network, configurable: true, writable: true });
globalThis.window = { addEventListener: () => {}, removeEventListener: () => {} };
function mount(scope, submit) {
    mountedHooks = [];
    const queue = useOfflineScanQueue(scope, submit, 7);
    mountedHooks.forEach((hook) => hook());
    return queue;
}
const stored = (scope) => JSON.parse(store.get(`kizai.offline-scans.7.${scope}`) ?? 'null');
// Shapes of the errors thrown by Inertia's HTTP client (`@inertiajs/core` httpErrors).
const networkError = () => Object.assign(new Error('Network error'), { name: 'HttpNetworkError', code: 'ERR_NETWORK' });
const responseError = (status) => Object.assign(new Error(`Request failed with status ${status}`), { name: 'HttpResponseError', response: { status } });
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

(async () => {
__SCENARIO__
})().catch((error) => { console.error(error); process.exit(1); });
JS;

        $process = new Process(['node', '-e', str_replace('__SCENARIO__', $scenario, $harness)], dirname(__DIR__, 2));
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

    public function test_a_request_without_an_http_response_is_staged_even_when_the_browser_reports_online(): void
    {
        $this->assertScenarioPasses(<<<'JS'
assert.equal(isScanNetworkFailure(networkError()), true);
assert.equal(isScanNetworkFailure(responseError(422)), false, 'An answered request is never offline');
assert.equal(isScanNetworkFailure(responseError(500)), false);
assert.equal(isScanNetworkFailure(Object.assign(new Error('cancelled'), { name: 'HttpCancelledError' })), false);
assert.equal(isScanNetworkFailure(new TypeError('response.items is not iterable')), false, 'A bug after the response is not a network failure');
assert.equal(isScanNetworkFailure(null), false);

let reachable = false;
const submitted = [];
const queue = mount('packing:01NET', async (code) => {
    if (!reachable) { throw networkError(); }
    if (code === 'BAD-1') { throw responseError(422); }
    submitted.push(code);
});

network.onLine = true;
assert.equal(await queue.stageOrSubmit('CAM-001'), 'staged', 'The scan is kept instead of being dropped');
assert.equal(await queue.stageOrSubmit('CAM-002'), 'staged');
assert.equal(await queue.stageOrSubmit('CAM-001'), 'staged');
assert.deepEqual(queue.pendingCodes.value, ['CAM-001', 'CAM-002'], 'Duplicates are staged once');
assert.deepEqual(stored('packing:01NET'), ['CAM-001', 'CAM-002']);
assert.equal(queue.syncError.value, null);

reachable = true;
await assert.rejects(queue.stageOrSubmit('BAD-1'), /422/, 'Validation errors still reach the caller');
assert.deepEqual(queue.pendingCodes.value, ['CAM-001', 'CAM-002'], 'A rejected scan is not staged');

assert.equal(await queue.stageOrSubmit('CAM-003'), 'submitted');
await settle();
assert.deepEqual(submitted, ['CAM-003', 'CAM-001', 'CAM-002'], 'A scan that reaches the server drains the staged ones');
assert.deepEqual(queue.pendingCodes.value, []);
assert.deepEqual(stored('packing:01NET'), []);
JS, 'Network failure staging passed');
    }

    public function test_the_manual_sync_always_tries_and_reports_a_network_that_is_still_down(): void
    {
        $this->assertScenarioPasses(<<<'JS'
let reachable = false;
const attempts = [];
const submitted = [];
store.set('kizai.offline-scans.7.packing:01SYNC', JSON.stringify(['CAM-001', 'BAD-1', 'CAM-003']));
network.onLine = false;
const queue = mount('packing:01SYNC', async (code) => {
    attempts.push(code);
    if (!reachable) { throw networkError(); }
    if (code === 'BAD-1') { throw responseError(422); }
    submitted.push(code);
});
await settle();
assert.deepEqual(attempts, [], 'Nothing is sent automatically while the browser is offline');

await queue.syncPending();
assert.deepEqual(attempts, [], 'The automatic sync stays quiet while offline');

await queue.syncNow();
assert.deepEqual(attempts, ['CAM-001'], 'The manual sync tries even when the browser reports offline');
assert.deepEqual(queue.pendingCodes.value, ['CAM-001', 'BAD-1', 'CAM-003'], 'Nothing is lost when the network is still down');
assert.match(queue.syncError.value, /réseau est toujours indisponible/);
assert.equal(queue.syncing.value, false);

network.onLine = true;
await queue.syncNow();
assert.match(queue.syncError.value, /réseau est toujours indisponible/, 'Online according to the browser, but still unreachable');
assert.deepEqual(queue.pendingCodes.value, ['CAM-001', 'BAD-1', 'CAM-003']);

reachable = true;
await queue.syncNow();
assert.deepEqual(submitted, ['CAM-001'], 'The replay stops at the scan the server rejects');
assert.deepEqual(queue.pendingCodes.value, ['BAD-1', 'CAM-003']);
assert.equal(queue.syncError.value, 'La synchronisation est interrompue. Vérifiez le premier scan en attente.');

queue.removePending(0);
await queue.syncNow();
assert.deepEqual(submitted, ['CAM-001', 'CAM-003']);
assert.deepEqual(queue.pendingCodes.value, []);
assert.equal(queue.syncError.value, null);

const running = [];
let release;
const slow = mount('packing:01BUSY', (code) => new Promise((resolve) => { running.push(code); release = resolve; }));
network.onLine = false;
await slow.stageOrSubmit('CAM-009');
network.onLine = true;
const first = slow.syncNow();
assert.equal(slow.syncing.value, true, 'The sync state is exposed while replaying');
await slow.syncNow();
assert.deepEqual(running, ['CAM-009'], 'A second sync does not replay the same scan concurrently');
release();
await first;
assert.equal(slow.syncing.value, false);
JS, 'Manual sync passed');
    }
}
