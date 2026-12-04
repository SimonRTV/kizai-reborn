<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Mounts the real `NativeSelect.vue` with the Vue renderer (on a minimal DOM) inside a form-like parent whose
 * slot re-renders, the way an Inertia `<Form>` slot does when `processing` or `errors` change.
 */
class NativeSelectBehaviourTest extends TestCase
{
    private function runScenario(string $scenario): Process
    {
        $harness = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const ts = require('typescript');
const core = require('@vue/runtime-core');
const dom = require('@vue/runtime-dom');
const sfc = require('@vue/compiler-sfc');
const { compile } = require('@vue/compiler-dom');

class El {
    constructor(tag) { this.tagName = tag.toUpperCase(); this.rawValue = ''; this.attrs = {}; this.children = []; this.parentNode = null; this.listeners = {}; this.style = {}; this.selected = false; this.multiple = false; }
    get form() { let node = this.parentNode; while (node && node.tagName !== 'FORM') { node = node.parentNode; } return node ?? null; }
    get options() { const found = []; const walk = (node) => (node.children || []).forEach((child) => { if (child.tagName === 'OPTION') { found.push(child); } else { walk(child); } }); walk(this); return found; }
    get selectedIndex() { return this.options.findIndex((option) => option.selected); }
    set selectedIndex(index) { this.options.forEach((option, position) => { option.selected = position === index; }); }
    get value() { if (this.tagName !== 'SELECT') { return this.rawValue; } const chosen = this.options.find((option) => option.selected); return chosen ? chosen.rawValue : ''; }
    set value(value) { if (this.tagName === 'SELECT') { this.options.forEach((option) => { option.selected = option.rawValue === String(value); }); } else { this.rawValue = value == null ? '' : String(value); } }
    setAttribute(name, value) { this.attrs[name] = value; if (name === 'value') { this.rawValue = String(value); } }
    removeAttribute(name) { delete this.attrs[name]; }
    getAttribute(name) { return this.attrs[name] ?? null; }
    hasAttribute(name) { return name in this.attrs; }
    addEventListener(type, listener) { (this.listeners[type] ??= new Set()).add(listener); }
    removeEventListener(type, listener) { this.listeners[type]?.delete(listener); }
    dispatchEvent(event) { event.target = this; [...(this.listeners[event.type] ?? [])].forEach((listener) => listener(event)); return true; }
}
globalThis.Event = class { constructor(type) { this.type = type; this.timeStamp = Date.now() + 1e6; } };
globalThis.window = { setTimeout: (callback) => setTimeout(callback, 0) };
globalThis.document = { createEvent: () => ({ timeStamp: 0 }) };
const { createApp } = core.createRenderer({
    insert(child, parent, anchor) { child.parentNode = parent; const index = anchor ? parent.children.indexOf(anchor) : -1; if (index >= 0) { parent.children.splice(index, 0, child); } else { parent.children.push(child); } },
    remove(child) { const parent = child.parentNode; if (parent) { parent.children.splice(parent.children.indexOf(child), 1); } },
    createElement: (tag) => new El(tag),
    createText: (text) => ({ text, parentNode: null }),
    createComment: (comment) => ({ comment, parentNode: null }),
    setText(node, text) { node.text = text; },
    setElementText(element, text) { element.textContent = text; },
    parentNode: (node) => node.parentNode,
    nextSibling(node) { const parent = node.parentNode; return parent ? parent.children[parent.children.indexOf(node) + 1] ?? null : null; },
    querySelector: () => null,
    setScopeId() {},
    insertStaticContent() {},
    patchProp: dom.patchProp,
});
const find = (node, tag, found = []) => { if (node.tagName === tag) { found.push(node); } (node.children || []).forEach((child) => find(child, tag, found)); return found; };
const vue = { ...core, ...dom };

function component(path) {
    const { descriptor } = sfc.parse(fs.readFileSync(path, 'utf8'));
    const script = sfc.compileScript(descriptor, { id: 'native-select', inlineTemplate: true });
    const compiled = ts.transpileModule(script.content, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled)((name) => {
        if (name === 'vue') { return vue; }
        if (name === '@/lib/utils') { return { cn: (...classes) => classes.filter(Boolean).join(' ') }; }
        return require(name);
    }, module, module.exports);
    return module.exports.default;
}

const NativeSelect = component('resources/js/components/ui/native-select/NativeSelect.vue');
const FormLike = { setup(_, { slots }) { const processing = core.ref(false); FormLike.processing = processing; return () => core.h('form', null, slots.default({ processing: processing.value })); } };
const options = '<option value="">Aucun</option><option :value="3">Studio</option><option :value="4">Van 2</option>';
const render = new Function('Vue', compile(`<FormLike v-slot="{ processing }">
    <select name="raw" :value="stored ?? ''">${options}</select>
    <NativeSelect name="uncontrolled" id="location" required :default-value="stored ?? ''">${options}</NativeSelect>
    <NativeSelect name="controlled" v-model="chosen" :disabled="processing">${options}</NativeSelect>
    <span>{{ search }} {{ processing }}</span>
</FormLike>`, { mode: 'function', prefixIdentifiers: true }).code)(vue);
const state = core.reactive({ stored: 3, chosen: '', search: '' });
const root = new El('div');
createApp({ components: { FormLike, NativeSelect }, setup: () => state, render }).mount(root);
const form = find(root, 'FORM')[0];
const [raw, uncontrolled, controlled] = find(root, 'SELECT');
const choose = (element, value) => { element.value = String(value); element.dispatchEvent(new Event('change')); };
const rerenderSlot = async () => { state.search += 'x'; await core.nextTick(); FormLike.processing.value = true; await core.nextTick(); FormLike.processing.value = false; await core.nextTick(); };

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
        $process = $this->runScenario($scenario."\nconsole.log('".$marker."');");

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertStringContainsString($marker, $process->getOutput());
    }

    public function test_a_choice_survives_slot_re_renders_and_failed_submits(): void
    {
        $this->assertScenarioPasses(<<<'JS'
assert.equal(uncontrolled.value, '3', 'default-value selects the stored option');
assert.equal(controlled.value, '', 'v-model selects the bound option');
assert.equal(uncontrolled.attrs.name, 'uncontrolled', 'name falls through to the select');
assert.equal(uncontrolled.attrs.id, 'location', 'id falls through to the select');
assert.ok('required' in uncontrolled.attrs || uncontrolled.required === true, 'required falls through to the select');

choose(raw, 4);
choose(uncontrolled, 4);
choose(controlled, 4);
await core.nextTick();
assert.equal(state.chosen, 4, 'v-model receives the typed option value');

await rerenderSlot();
assert.equal(raw.value, '3', 'Baseline: a raw select bound with :value is reverted by the re-render');
assert.equal(uncontrolled.value, '4', 'The uncontrolled choice is kept');
assert.equal(controlled.value, '4', 'The controlled choice is kept');

state.chosen = 3;
await core.nextTick();
assert.equal(controlled.value, '3', 'The owner of a v-model can still change the selection');
JS, 'Re-render passed');
    }

    public function test_a_form_reset_is_followed_instead_of_restoring_the_previous_choice(): void
    {
        $this->assertScenarioPasses(<<<'JS'
choose(uncontrolled, 4);
choose(controlled, 4);
await core.nextTick();

// Inertia's <Form> reset writes the default values to the DOM without change events, then dispatches `reset`.
uncontrolled.value = '3';
controlled.value = '';
form.dispatchEvent(new Event('reset'));
await new Promise((resolve) => setTimeout(resolve, 5));
await core.nextTick();
assert.equal(state.chosen, '', 'The reset is reported to the v-model owner');

await rerenderSlot();
assert.equal(uncontrolled.value, '3', 'The uncontrolled select stays reset after a re-render');
assert.equal(controlled.value, '', 'The controlled select stays reset after a re-render');
JS, 'Reset passed');
    }
}
