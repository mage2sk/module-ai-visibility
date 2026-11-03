// Copyright © Panth Infotech. All rights reserved.
//
// Node 22 tests for view/frontend/web/js/webmcp.js (node:test + node:assert only, no packages).
// Run from the module root: node --test "Test/Js/*.test.mjs"
//
// This file: loading, registration (document / navigator / provideContext), schemas, input validation,
// beacons and the "never throw" guarantees. Tool requests: tools.test.mjs; add_to_cart: cart.test.mjs.
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { source, load, makeConfig, ALL_TOOLS, plain } from './harness.mjs';

describe('loading and registration', () => {
    test('runs in a bare sandbox without a DOM and registers nothing', () => {
        const calls = [];
        const modelContext = { registerTool: (tool) => calls.push(tool) };
        const sandbox = { document: { modelContext }, navigator: { modelContext } };
        sandbox.window = sandbox;
        assert.doesNotThrow(() => vm.runInNewContext(source, sandbox));
        assert.equal(calls.length, 0);
    });

    test('registers on document.modelContext with a page AbortSignal', () => {
        const b = load({ mc: 'document' });
        assert.deepEqual(b.registered.map((t) => t.name), ['search_products', 'get_product', 'get_cart']);
        b.registerOptions.forEach((o) => {
            assert.ok(o && o.signal, 'signal passed');
            assert.equal(typeof o.signal.aborted, 'boolean');
            assert.equal(o.signal.aborted, false);
        });
        assert.equal(b.registerOptions[0].signal, b.registerOptions[2].signal, 'one controller per page');
        assert.equal(b.fetchCalls.length, 0, 'registration makes no request');
    });

    test('registers on navigator.modelContext when document has none', () => {
        const b = load({ mc: 'navigator' });
        assert.deepEqual(b.registered.map((t) => t.name), ['search_products', 'get_product', 'get_cart']);
    });

    test('prefers document.modelContext when both exist', () => {
        const b = load({ mc: 'both' });
        assert.equal(b.registered.length, 3);
    });

    test('falls back to provideContext only when registerTool is missing', () => {
        const b = load({ mc: 'provide' });
        assert.equal(b.registered.length, 0);
        assert.equal(b.provided.length, 1);
        assert.deepEqual(plain(b.provided[0].tools.map((t) => t.name)), ['search_products', 'get_product', 'get_cart']);
        assert.equal(typeof b.provided[0].tools[0].execute, 'function');
    });

    test('does nothing without modelContext', () => {
        const b = load({ mc: 'none' });
        assert.equal(b.registered.length + b.provided.length, 0);
        assert.equal(b.sandbox.panthAivWebmcp, undefined);
    });

    test('registers every enabled tool in WebmcpTools order, add_to_cart only when enabled', () => {
        const all = load({ wm: { t: ['add_to_cart', 'get_cart', 'search_products', 'get_product'] } });
        assert.deepEqual(all.registered.map((t) => t.name), ALL_TOOLS);
        const one = load({ wm: { t: ['get_cart'] } });
        assert.deepEqual(one.registered.map((t) => t.name), ['get_cart']);
        const def = load();
        assert.ok(!def.tools.has('add_to_cart'));
    });

    test('ignores unknown tool names and an empty list', () => {
        assert.deepEqual(load({ wm: { t: ['checkout', 'get_cart', 'place_order'] } }).registered.map((t) => t.name), ['get_cart']);
        const none = load({ wm: { t: [] } });
        assert.equal(none.registered.length, 0);
        assert.equal(none.sandbox.panthAivWebmcp, undefined);
    });

    test('without a GraphQL URL only get_cart is registered', () => {
        const b = load({ wm: { g: '', t: ALL_TOOLS } });
        assert.deepEqual(b.registered.map((t) => t.name), ['get_cart']);
    });

    test('missing, broken or partial config registers nothing and never throws', () => {
        for (const config of [null, '{not json', '[]', '{"u":"/x"}', JSON.stringify({ wm: { t: 'get_cart', b: '/' } }),
            JSON.stringify({ wm: { t: ['get_cart'] } }), JSON.stringify({ wm: { t: ['get_cart'], b: 7 } })]) {
            const b = load({ config });
            assert.equal(b.registered.length, 0, String(config));
        }
    });

    test('a throwing registerTool for one tool keeps the others', () => {
        const b = load({ mc: 'throwing' });
        assert.deepEqual(b.registered.map((t) => t.name), ['search_products', 'get_cart']);
    });

    test('loads only once per page', () => {
        const b = load({ preloaded: true });
        assert.equal(b.registered.length, 0);
    });

    test('needs fetch and AbortController', () => {
        assert.equal(load({ noFetch: true }).registered.length, 0);
        assert.equal(load({ noAbortController: true }).registered.length, 0);
    });

    test('max results is clamped to 1-25 and defaults to 10', () => {
        const max = (n) => load({ wm: { n } }).tools.get('search_products').inputSchema.properties.limit.maximum;
        assert.equal(max(10), 10);
        assert.equal(max(25), 25);
        assert.equal(max(99), 25);
        assert.equal(max(0), 10);
        assert.equal(max(-3), 1);
        assert.equal(max('7'), 7);
        assert.equal(max(undefined), 10);
    });
});

describe('tool definitions', () => {
    const b = load({ wm: { t: ALL_TOOLS, n: 12 } });

    test('names, descriptions and only the WebMCP fields', () => {
        for (const t of b.registered) {
            assert.deepEqual(plain(Object.keys(t).sort()), ['annotations', 'description', 'execute', 'inputSchema', 'name']);
            assert.ok(t.description.length > 20 && t.description.length < 400);
            assert.match(t.description, /^[\x20-\x7e]+$/, 'ASCII description');
        }
    });

    test('annotations', () => {
        const a = (n) => b.tools.get(n).annotations;
        for (const n of ['search_products', 'get_product', 'get_cart']) {
            assert.equal(a(n).readOnlyHint, true, n);
            assert.equal(a(n).untrustedContentHint, true, n);
            assert.ok(!a(n).consequentialHint, n);
        }
        assert.ok(!a('add_to_cart').readOnlyHint);
        assert.ok(!a('add_to_cart').untrustedContentHint, 'returns no catalogue text, only a fixed message and the URL');
        assert.equal(a('add_to_cart').consequentialHint, true);
    });

    test('schemas', () => {
        assert.deepEqual(plain(b.tools.get('search_products').inputSchema), {
            type: 'object',
            properties: {
                query: { type: 'string', minLength: 1, maxLength: 100, description: 'Search words' },
                limit: { type: 'integer', minimum: 1, maximum: 12, description: 'Maximum results' }
            },
            required: ['query'],
            additionalProperties: false
        });
        const gp = b.tools.get('get_product').inputSchema;
        assert.deepEqual(plain(Object.keys(gp.properties)), ['sku', 'url']);
        assert.deepEqual(plain(gp.required), [], 'one of sku / url is checked by the tool');
        assert.equal(gp.properties.sku.maxLength, 64);
        assert.equal(gp.properties.url.maxLength, 2048);
        assert.equal(gp.additionalProperties, false);
        assert.deepEqual(plain(b.tools.get('get_cart').inputSchema), { type: 'object', properties: {}, required: [], additionalProperties: false });
        const ac = b.tools.get('add_to_cart').inputSchema;
        assert.deepEqual(plain(ac.required), ['sku']);
        assert.deepEqual([ac.properties.qty.minimum, ac.properties.qty.maximum], [1, 100]);
        assert.equal(ac.properties.options.type, 'object');
        assert.equal(ac.properties.options.additionalProperties.type, 'integer');
        for (const t of b.registered) {
            assert.doesNotThrow(() => JSON.stringify(t.inputSchema));
        }
    });
});

describe('input validation (before any request)', () => {
    const cases = [
        ['search_products', {}, /query is required/],
        ['search_products', { query: '' }, /query must be text of 1-100/],
        ['search_products', { query: 'x'.repeat(101) }, /query must be text/],
        ['search_products', { query: 5 }, /query must be text/],
        ['search_products', { query: '   ' }, /must not be blank/],
        ['search_products', { query: 'bag', limit: 0 }, /limit must be a whole number from 1 to 10/],
        ['search_products', { query: 'bag', limit: 11 }, /limit must be a whole number/],
        ['search_products', { query: 'bag', limit: 2.5 }, /limit must be a whole number/],
        ['search_products', { query: 'bag', limit: '3' }, /limit must be a whole number/],
        ['search_products', { query: 'bag', sort: 'price' }, /unknown argument sort/],
        ['search_products', null, /input must be an object/],
        ['search_products', [], /input must be an object/],
        ['search_products', 'not json', /input must be an object/],
        ['get_product', {}, /give a sku or a product URL/],
        ['get_product', { sku: '' }, /sku must be text/],
        ['get_product', { sku: ' ' }, /sku must not be blank/],
        ['get_product', { url: 'https://elsewhere.example/push-it-messenger-bag.html' }, /give a sku or a product URL/],
        ['get_product', { url: 'javascript:alert(1)' }, /give a sku or a product URL/],
        ['get_product', { url: 'https://hyva.test/' }, /give a sku or a product URL/],
        ['get_cart', { anything: 1 }, /unknown argument anything/],
        ['add_to_cart', {}, /sku is required/],
        ['add_to_cart', { sku: '24-WB04', qty: 0 }, /qty must be a whole number from 1 to 100/],
        ['add_to_cart', { sku: '24-WB04', qty: 101 }, /qty must be a whole number/],
        ['add_to_cart', { sku: '24-WB04', options: [] }, /options must be an object/],
        ['add_to_cart', { sku: '24-WB04', options: { color: 'Black' } }, /color must be a whole number/],
        ['add_to_cart', { sku: '24-WB04', options: { color: -1 } }, /color must be a whole number/],
        ['add_to_cart', { sku: ' ' }, /sku must not be blank/],
        ['add_to_cart', { sku: '24-WB04', checkout: true }, /unknown argument checkout/]
    ];
    for (const [tool, args, re] of cases) {
        test(tool + ' ' + JSON.stringify(args), async () => {
            const b = load({ wm: { t: ALL_TOOLS } });
            const { json } = await b.run(tool, args);
            assert.equal(json.ok, false);
            assert.match(json.error, /^Invalid input: /);
            assert.match(json.error, re);
            assert.equal(b.requests().length, 0, 'no store request');
            assert.deepEqual(b.beacons(), [{ t: 'mcp', tool, ok: 0, n: 1 }], 'validation errors count as errors');
            assert.equal(b.timers.size, 0, 'no timer left');
        });
    }

    test('arguments may arrive as a JSON string; undefined means {}', async () => {
        const b = load();
        const s = await b.run('search_products', '{"query":"bag","limit":1}');
        assert.equal(s.json.length, 1);
        const c = await b.run('get_cart', undefined);
        assert.equal(c.json.count, 0);
    });

    test('property names are not echoed raw (HTML stripped, clipped)', async () => {
        const b = load();
        const { json } = await b.run('get_cart', { ['<img src=x onerror=alert(1)>' + 'k'.repeat(100)]: 1 });
        assert.ok(!json.error.includes('<'));
        assert.ok(json.error.length < 80);
    });
});

describe('beacons', () => {
    test('one beacon per call with exactly t, tool, ok, n; n = 1 only on the first call of the session; not found is ok', async () => {
        const b = load();
        await b.run('search_products', { query: 'bag' });
        await b.run('get_cart', {});
        await b.run('get_product', { sku: 'NOPE' });
        assert.deepEqual(b.beacons(), [
            { t: 'mcp', tool: 'search_products', ok: 1, n: 1 },
            { t: 'mcp', tool: 'get_cart', ok: 1, n: 0 },
            { t: 'mcp', tool: 'get_product', ok: 1, n: 0 }
        ]);
        assert.equal(b.storage.get('panth_aiv_m'), '1');
        const call = b.beaconCalls()[0];
        assert.equal(call.url, 'https://hyva.test/panth_aiv/collect/index/');
        assert.equal(call.init.method, 'POST');
        assert.equal(call.init.keepalive, true);
        assert.equal(call.init.credentials, 'same-origin');
        assert.deepEqual(call.init.headers, { 'Content-Type': 'text/plain' });
        assert.equal(typeof call.init.body, 'string');
    });

    test('session flag already set: n = 0', async () => {
        const b = load({ session: { panth_aiv_m: '1' } });
        await b.run('get_cart', {});
        assert.deepEqual(b.beacons(), [{ t: 'mcp', tool: 'get_cart', ok: 1, n: 0 }]);
    });

    test('the collector snippet key "panth_aiv" does not count as an agent session', async () => {
        const b = load({ session: { panth_aiv: '2' } });
        await b.run('get_cart', {});
        assert.equal(b.beacons()[0].n, 1);
    });

    test('sessionStorage throwing: n = 0 and the tool still works', async () => {
        const b = load({ sessionThrows: true });
        const { json } = await b.run('get_cart', {});
        assert.equal(json.count, 0);
        assert.deepEqual(b.beacons(), [{ t: 'mcp', tool: 'get_cart', ok: 1, n: 0 }]);
    });

    test('no beacon when k = 0 or k missing', async () => {
        for (const k of [0, undefined, '1', true]) {
            const b = load({ wm: { k } });
            await b.run('get_cart', {});
            assert.equal(b.beaconCalls().length, 0, String(k));
            assert.equal(b.storage.has('panth_aiv_m'), false);
        }
    });

    test('no beacon without a collect URL', async () => {
        const config = makeConfig('hyva');
        delete config.u;
        const b = load({ config });
        await b.run('get_cart', {});
        assert.equal(b.beaconCalls().length, 0);
    });

    test('beacon failures (rejected or throwing fetch) are swallowed', async () => {
        const rejected = load({ storeOpts: { fail: { beacon: 'network' } } });
        assert.equal((await rejected.run('get_cart', {})).json.count, 0);
        const b = load();
        const realFetch = b.sandbox.fetch;
        b.sandbox.fetch = (url, init) => {
            if (url.endsWith('/collect/index/')) {
                throw new Error('boom');
            }
            return realFetch(url, init);
        };
        assert.equal((await b.run('get_cart', {})).json.count, 0);
    });

    test('beacons never carry the query, sku or URL', async () => {
        const b = load({ wm: { t: ALL_TOOLS } });
        await b.run('search_products', { query: 'secret words' });
        await b.run('get_product', { sku: 'MH01' });
        await b.run('add_to_cart', { sku: '24-WB04' });
        for (const c of b.beaconCalls()) {
            assert.doesNotMatch(c.init.body, /secret|MH01|WB04|hyva\.test/);
            assert.deepEqual(Object.keys(JSON.parse(c.init.body)), ['t', 'tool', 'ok', 'n']);
        }
    });
});

describe('robustness', () => {
    test('every execute resolves to a string, even when fetch itself throws synchronously', async () => {
        const b = load({ wm: { t: ALL_TOOLS } });
        b.sandbox.fetch = () => { throw new Error('sync boom'); };
        for (const [tool, args] of [['search_products', { query: 'bag' }], ['get_product', { sku: 'MH01' }],
            ['get_cart', {}], ['add_to_cart', { sku: '24-WB04' }]]) {
            const raw = await b.tools.get(tool).execute(args);
            assert.equal(typeof raw, 'string');
            assert.deepEqual(JSON.parse(raw), { ok: false, error: 'The store could not be reached' });
        }
    });

    test('a client object without a signal (or a junk one) is fine', async () => {
        const b = load();
        assert.equal((await b.run('get_cart', {}, {})).json.count, 0);
        assert.equal((await b.run('get_cart', {}, { signal: {} })).json.count, 0);
        assert.equal((await b.run('get_cart', {}, null)).json.count, 0);
    });

    test('results are compact JSON (no indentation)', async () => {
        const b = load();
        const { raw } = await b.run('search_products', { query: 'bag' });
        assert.ok(!raw.includes('\n'));
        assert.equal(raw, JSON.stringify(JSON.parse(raw)));
    });

    test('the source uses no eval, Function, inline handlers, document.write or navigation', () => {
        assert.doesNotMatch(source, /\beval\s*\(|new Function|Function\(|document\.write|innerHTML|\.onclick|setAttribute\('on/);
        assert.doesNotMatch(source, /location\.(href\s*=|assign|replace|reload)|window\.open|\.submit\(/);
        // ES2017 ceiling: no optional chaining, nullish coalescing, optional catch binding, object spread,
        // async iteration, regex lookbehind / named groups / s flag, or post-2017 library calls
        assert.doesNotMatch(source, /\?\.[a-z_$(\[]|\?\?|catch\s*\{|\.\.\.[A-Za-z_$({\[]|for\s+await|\(\?<[=!A-Za-z]/i);
        assert.doesNotMatch(source, /\.(finally|flat|flatMap|matchAll|replaceAll|at|fromEntries|trimStart|trimEnd)\(|\/[gimuy]*s[gimuy]*\.test/);
        assert.doesNotMatch(source, /require\(\[|define\(/, 'never loads RequireJS modules');
    });
});
