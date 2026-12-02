import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const handler = source.slice(source.indexOf('const lazyModalRequests ='), source.indexOf('Alpine.start();'));

function page(fetch) {
    const handlers = {};
    const timers = new Map();
    const nodes = new Map();
    const notices = [];
    let clock = 0;
    function element(tag) {
        const node = {
            tag, open: false, children: [], attributes: {},
            setAttribute(k, v) { this.attributes[k] = v; },
            removeAttribute(k) { delete this.attributes[k]; },
            append(...children) { this.children.push(...children); },
            addEventListener() {},
            showModal() { this.open = true; },
            close() { this.open = false; },
            remove() {},
        };
        if (tag === 'template') {
            node.content = { querySelector: () => ({ ...element('dialog'), id: 'edit-user-modal-1' }) };
        }
        return node;
    }
    const document = {
        addEventListener: (name, fn) => { handlers[name] = fn; },
        getElementById: id => nodes.get(id),
        createElement: element,
        body: { append(node) {
            if (node.querySelector) { const dialog = node.querySelector(); nodes.set(dialog.id, dialog); }
            if (node.attributes?.role === 'alert') notices.push(node.children[0].textContent);
        } },
    };
    const window = {
        setTimeout: (fn, ms) => { const id = ++clock; timers.set(id, { fn, ms }); return id; },
        clearTimeout: id => timers.delete(id),
    };
    vm.runInNewContext(handler, { document, window, fetch, AbortController, Alpine: { initTree() {} }, queueMicrotask });
    const trigger = { ...element('a'), dataset: { lazyModalUrl: '/users/1/edit-modal', lazyModalTarget: 'edit-user-modal-1' } };
    const click = () => handlers.click({ target: { closest: () => trigger }, preventDefault() {} });
    return { click, trigger, timers, nodes, notices };
}

test('modal memuat sekali saat klik ganda dan memakai ulang dialog yang sudah tersedia', async () => {
    let calls = 0;
    let finish;
    const state = page((_url, options) => {
        calls++;
        assert.equal(options.credentials, 'same-origin');
        assert.ok(options.signal instanceof AbortSignal);
        return new Promise(resolve => { finish = resolve; });
    });
    const first = state.click();
    const second = state.click();
    assert.equal(calls, 1);
    finish({ ok: true, text: async () => '<dialog id="edit-user-modal-1"></dialog>' });
    await Promise.all([first, second]);
    assert.equal(state.nodes.get('edit-user-modal-1').open, true);
    assert.equal(state.timers.size, 0);
    await state.click();
    assert.equal(calls, 1);
});

test('modal timeout melepas loading dan dapat dimuat ulang tanpa request tertumpuk', async () => {
    let calls = 0;
    const state = page((_url, options) => {
        calls++;
        if (calls > 1) return Promise.resolve({ ok: true, text: async () => '<dialog></dialog>' });
        return new Promise((_resolve, reject) => options.signal.addEventListener('abort', () => {
            const error = new Error('aborted');
            error.name = 'AbortError';
            reject(error);
        }));
    });
    const pending = state.click();
    [...state.timers.values()].find(timer => timer.ms === 25000).fn();
    await pending;
    assert.equal(state.trigger.attributes['aria-busy'], undefined);
    assert.match(state.notices[0], /terlalu lama/);
    await state.click();
    assert.equal(calls, 2);
    assert.equal(state.nodes.get('edit-user-modal-1').open, true);
});
