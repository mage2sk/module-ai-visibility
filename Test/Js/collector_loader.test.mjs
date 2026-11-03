// Copyright © Panth Infotech. All rights reserved.
//
// Node 22 tests for the storefront snippet Block/Collector.php SCRIPT and its WebMCP loader (1.3).
// Run from the module root: node --test "Test/Js/*.test.mjs"   (node:test + node:assert only, no packages)
//
// The snippet is read from the PHP heredoc and run in a vm sandbox with a tiny fake window/document.
// Checks: no script element without modelContext (document or navigator), exactly one with it, on every page
// view (also after the session beacon flag is set), and the beacons are the same as without the loader.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';
import vm from 'node:vm';

const php = readFileSync(fileURLToPath(new URL('../../Block/Collector.php', import.meta.url)), 'utf8')
    .replace(/\r\n/g, '\n');
const SCRIPT = /<<<'JS'\n([\s\S]*?)\nJS;/.exec(php)[1];
const LOADER = /try\{var M=d\.modelContext[\s\S]*?catch\(z\)\{\}(?=function run\(\))/.exec(SCRIPT)[0];
const BASE = SCRIPT.replace(LOADER, '');

// SHA-256 and size of the released 1.2.0 snippet.
const SHA_1_2 = '9eedff79629a6eb4f3c047b0db7dfb7d0f3b4207ce7c519fabe3faa15c6f3a6b';
const BYTES_1_2 = 1572;

const CFG = {
    u: 'https://shop.test/panth_aiv/collect/index/',
    h: { 'chatgpt.com': 'chatgpt' },
    s: { chatgpt: 'chatgpt' },
    c: '(^|[.-])(ai|gpt)([.-]|$)',
    n: ['google.*'],
    r: 100,
    q: 0,
};
const WM = {
    u: 'https://shop.test/static/version1/frontend/V/t/en_US/Panth_AiVisibility/js/webmcp.js',
    t: ['search_products', 'get_product', 'get_cart'],
    n: 10,
    g: 'https://shop.test/graphql',
    sc: 'default',
    b: 'https://shop.test/',
    k: 1,
};

/**
 * Run a snippet once like a page view; returns the beacons and the injected script elements.
 */
function page(source, {
    cfg = CFG,
    wm = null,
    referrer = '',
    path = '/gear/bag.html',
    search = '',
    store = {},
    docMc = false,
    navMc = false,
    readyState = 'complete',
    noConfig = false,
    rawConfig = null,
} = {}) {
    const fetches = [];
    const scripts = [];
    const created = [];
    const config = noConfig ? null
        : { textContent: rawConfig !== null ? rawConfig : JSON.stringify(wm ? { ...cfg, wm } : cfg) };
    const listeners = {};
    const document = {
        readyState,
        referrer,
        getElementById: (id) => (id === 'panth-aiv-cfg' ? config : null),
        createElement: (tag) => {
            const el = { tagName: tag.toUpperCase(), async: true, src: '' };
            created.push(el);
            return el;
        },
        head: { append: (el) => scripts.push(el), appendChild: (el) => scripts.push(el) },
    };
    if (docMc) {
        document.modelContext = { registerTool() {} };
    }
    const navigator = navMc ? { modelContext: { registerTool() {} } } : {};
    const window = {
        document,
        navigator,
        location: { hostname: 'shop.test', pathname: path, search },
        sessionStorage: {
            getItem: (k) => (k in store ? store[k] : null),
            setItem: (k, v) => { store[k] = String(v); },
        },
        fetch: (url, init) => {
            fetches.push({ url, body: JSON.parse(init.body), init });
            return Promise.resolve({});
        },
        requestIdleCallback: (fn) => fn(),
        setTimeout: (fn) => fn(),
        addEventListener: (type, fn) => { listeners[type] = fn; },
        URL,
        URLSearchParams,
    };
    window.window = window;
    vm.runInNewContext(source, window);
    if (listeners.load) {
        listeners.load();
    }
    return { fetches, scripts, created, store };
}

const SCENARIOS = {
    'ai referrer': { referrer: 'https://chatgpt.com/c/1?x=1' },
    'ai utm': { search: '?utm_source=ChatGPT' },
    candidate: { referrer: 'https://chat.gpt.example.invalid/' },
    'non-ai host': { referrer: 'https://www.google.com/' },
    'internal referrer': { referrer: 'https://shop.test/other' },
    'direct deep landing': {},
    'direct home page': { path: '/' },
    'session already has an ai beacon': { referrer: 'https://chatgpt.com/', store: { panth_aiv: '2' } },
    'page still loading': { referrer: 'https://chatgpt.com/', readyState: 'interactive' },
};

test('the snippet without the loader is the released 1.2.0 snippet byte for byte', () => {
    assert.equal(Buffer.byteLength(BASE), BYTES_1_2);
    assert.equal(createHash('sha256').update(BASE).digest('hex'), SHA_1_2);
});

test('the loader adds at most 220 bytes and keeps the snippet under 2 KB', () => {
    const added = Buffer.byteLength(SCRIPT) - BYTES_1_2;
    assert.ok(added > 0 && added <= 220, `loader adds ${added} bytes`);
    assert.ok(Buffer.byteLength(SCRIPT) < 2048);
    assert.doesNotMatch(SCRIPT, /innerHTML|document\.write|eval\(|new Function/);
});

test('no script element without modelContext, even with wm in the config', () => {
    for (const [name, options] of Object.entries(SCENARIOS)) {
        const run = page(SCRIPT, { ...options, store: { ...(options.store || {}) }, wm: WM });
        assert.equal(run.scripts.length, 0, name);
        assert.equal(run.created.length, 0, name);
    }
});

test('no script element with modelContext when the config has no wm', () => {
    const run = page(SCRIPT, { docMc: true, navMc: true });
    assert.equal(run.scripts.length, 0);
});

test('exactly one async script with document.modelContext or navigator.modelContext', () => {
    for (const variant of [{ docMc: true }, { navMc: true }, { docMc: true, navMc: true }]) {
        const run = page(SCRIPT, { ...variant, wm: WM });
        assert.equal(run.scripts.length, 1, JSON.stringify(variant));
        assert.equal(run.scripts[0].tagName, 'SCRIPT');
        assert.equal(run.scripts[0].src, WM.u);
        assert.equal(run.scripts[0].async, true);
    }
});

test('the loader runs on every page view, also after the once-per-session beacon', () => {
    const store = {};
    const first = page(SCRIPT, { referrer: 'https://chatgpt.com/', store, docMc: true, wm: WM });
    assert.equal(first.fetches.length, 1);
    assert.equal(store.panth_aiv, '2');
    const second = page(SCRIPT, { referrer: 'https://chatgpt.com/', store, docMc: true, wm: WM });
    assert.equal(second.fetches.length, 0, 'beacon stays once per session');
    assert.equal(second.scripts.length, 1, 'tools load again on the next page');
    const internal = page(SCRIPT, { referrer: 'https://shop.test/', store, docMc: true, wm: WM });
    assert.equal(internal.scripts.length, 1);
});

test('the loader runs before the page load event (registration does not wait for idle)', () => {
    const run = page(SCRIPT, { readyState: 'loading', docMc: true, wm: WM, store: {} });
    assert.equal(run.scripts.length, 1);
});

test('a second snippet run on the same page does not inject again', () => {
    const fetches = [];
    const scripts = [];
    const config = { textContent: JSON.stringify({ ...CFG, wm: WM }) };
    const document = {
        readyState: 'complete',
        referrer: '',
        modelContext: { registerTool() {} },
        getElementById: () => config,
        createElement: () => ({ async: true, src: '' }),
        head: { append: (el) => scripts.push(el) },
    };
    const window = {
        document,
        navigator: {},
        location: { hostname: 'shop.test', pathname: '/', search: '' },
        sessionStorage: { getItem: () => null, setItem() {} },
        fetch: (u, i) => { fetches.push(i); return Promise.resolve({}); },
        requestIdleCallback: (fn) => fn(),
        addEventListener() {},
        URL,
        URLSearchParams,
    };
    window.window = window;
    const context = vm.createContext(window);
    vm.runInContext(SCRIPT, context);
    vm.runInContext(SCRIPT, context);
    assert.equal(scripts.length, 1);
});

test('broken or missing config never throws and injects nothing', () => {
    assert.equal(page(SCRIPT, { docMc: true, noConfig: true }).scripts.length, 0);
    const run = page(SCRIPT, { docMc: true, rawConfig: '{"u":', referrer: 'https://chatgpt.com/' });
    assert.equal(run.scripts.length, 0);
    assert.equal(run.fetches.length, 0);
});

test('beacons are identical to the 1.2.0 snippet, with and without WebMCP', () => {
    for (const [name, options] of Object.entries(SCENARIOS)) {
        const expected = page(BASE, { ...options, store: { ...(options.store || {}) } });
        for (const variant of [{}, { wm: WM }, { wm: WM, docMc: true }, { wm: WM, navMc: true }]) {
            const actual = page(SCRIPT, { ...options, ...variant, store: { ...(options.store || {}) } });
            assert.deepEqual(
                actual.fetches.map((f) => [f.url, f.body, f.init.keepalive, f.init.credentials]),
                expected.fetches.map((f) => [f.url, f.body, f.init.keepalive, f.init.credentials]),
                `${name} ${JSON.stringify(Object.keys(variant))}`
            );
            assert.deepEqual(actual.store, expected.store, name);
        }
    }
});

test('known beacon shapes (sanity check of the fake DOM)', () => {
    assert.deepEqual(page(SCRIPT, SCENARIOS['ai referrer']).fetches[0].body,
        { t: 'ai', h: 'chatgpt.com', u: '', p: '/gear/bag.html' });
    assert.deepEqual(page(SCRIPT, SCENARIOS['ai utm']).fetches[0].body,
        { t: 'ai', h: '', u: 'chatgpt', p: '/gear/bag.html' });
    assert.equal(page(SCRIPT, SCENARIOS.candidate).fetches[0].body.t, 'cand');
    assert.deepEqual(page(SCRIPT, { store: {} }).fetches[0].body, { t: 'land', p: '/gear/bag.html', s: 1 });
    assert.equal(page(SCRIPT, SCENARIOS['internal referrer']).fetches.length, 0);
    assert.equal(page(SCRIPT, SCENARIOS['non-ai host']).fetches.length, 0);
});
