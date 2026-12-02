import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const component = source.slice(source.indexOf('window.monitoringAutoRefresh ='), source.indexOf('window.ticketMonitoringModal ='));

function monitoring(fetch) {
    const timers = new Map();
    const window = { location: { origin: 'https://example.test', search: '?branch=7' }, setTimeout: (fn, ms) => { timers.set(ms, fn); return ms; }, clearTimeout: id => timers.delete(id), clearInterval() {} };
    const document = { hidden: false, activeElement: null, removeEventListener() {} };
    vm.runInNewContext(component, { window, document, fetch, AbortController, URL, Date, Intl });
    const state = window.monitoringAutoRefresh('/incident-monitoring/exclusions/refresh', 'same', null);
    state.$refs = { monitoringLiveContent: { querySelector: () => null, contains: () => false } };
    return { state, timers };
}

test('refresh meneruskan filter, membatasi request, dan tidak menumpuk saat request berjalan', async () => {
    let calls = 0;
    let resolve;
    const { state, timers } = monitoring((url, options) => {
        calls++;
        assert.equal(url.searchParams.get('branch'), '7');
        assert.ok(options.signal instanceof AbortSignal);
        return new Promise(done => { resolve = done; });
    });
    const running = state.refreshMonitoring();
    await state.refreshMonitoring();
    assert.equal(calls, 1);
    assert.ok(timers.has(25000));
    resolve({ ok: true, json: async () => ({ revision: 'same', updatedAt: '2026-12-02T00:00:00Z' }) });
    await running;
    assert.equal(state.monitoringRefreshing, false);
    assert.equal(timers.size, 0);
});

test('timeout melepas loading, mempertahankan data, dan manual refresh dapat mencoba lagi', async () => {
    let calls = 0;
    const { state, timers } = monitoring((_url, options) => {
        calls++;
        if (calls > 1) return Promise.resolve({ ok: true, json: async () => ({ revision: 'same', updatedAt: null }) });
        return new Promise((_resolve, reject) => options.signal.addEventListener('abort', () => reject(new Error('aborted'))));
    });
    const running = state.refreshMonitoring();
    timers.get(25000)();
    await running;
    assert.equal(state.monitoringRefreshing, false);
    assert.equal(state.monitoringRevision, 'same');
    assert.ok(state.monitoringRetryAfter > Date.now());
    await state.refreshMonitoring();
    assert.equal(calls, 1);
    await state.refreshMonitoring(true);
    assert.equal(calls, 2);
    assert.equal(state.monitoringRetryAfter, 0);
});
