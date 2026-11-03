// Copyright © Panth Infotech. All rights reserved.
//
// Node 22 tests for the second 1.3.0 fix round of view/frontend/web/js/webmcp.js: the add_to_cart time budget starts
// when a queued call begins, a call that timed out in the queue never reaches the store, a timeout or cancel after
// the POST ends in one more cart read (added / not added) or an "uncertain" answer; call() always answers (hostile
// input, odd signals); more invisible characters, entities, and urlKey checked against the store base URL.
// Run from the module root: node --test "Test/Js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { load, fixture, flush, SITES, ALL_TOOLS } from './harness.mjs';

const FK = 'AbCdEfGh12345678';
const cp = (...codes) => String.fromCodePoint(...codes);

async function settle(n = 20) {
    for (let i = 0; i < n; i++) {
        await flush();
    }
}

for (const site of ['hyva', 'luma']) {
    const { origin } = SITES[site];
    const withAdd = (o = {}) => load(Object.assign({ site, wm: { t: ALL_TOOLS }, cookie: 'form_key=' + FK }, o));
    const adds = (b) => b.requests().filter((r) => r.url.endsWith('/checkout/cart/add'));

    /**
     * cart/add that the store receives (the cart changes at once) but whose answer only comes when released,
     * or never (then it rejects on abort like a real fetch)
     */
    function slowAdds(b, mutate = true) {
        const route = b.store.route;
        const pending = [];
        b.store.route = (url, init, sb) => {
            if (!url.endsWith('/checkout/cart/add')) {
                return route(url, init, sb);
            }
            const done = mutate ? route(url, init, sb) : Promise.resolve({ ok: true, status: 200, json: async () => ({}) });
            return new Promise((resolve, reject) => {
                pending.push(() => done.then(resolve));
                init.signal.addEventListener('abort', () => {
                    const e = new Error('aborted');
                    e.name = 'AbortError';
                    reject(e);
                });
            });
        };
        return pending;
    }

    describe(site + ': add_to_cart time budget and timeout after the POST', () => {
        test('the 8 s budget restarts when the queued call begins (queue wait is not counted)', async () => {
            const b = withAdd();
            const pending = slowAdds(b);
            const p1 = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            await settle();
            const p2 = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            await settle();
            assert.equal(adds(b).length, 1);
            const queuedTimer = Math.max(...b.timers.keys());
            pending.shift()();
            await settle();
            assert.equal(JSON.parse(await p1).ok, true);
            assert.equal(b.timers.has(queuedTimer), false, 'the queue-wait timer was replaced');
            assert.equal(b.timers.size, 1);
            assert.equal([...b.timers.values()][0].ms, 8000, 'a fresh 8 s for the work itself');
            pending.shift()();
            assert.deepEqual(JSON.parse(await p2), { ok: true, message: 'Added to the cart', cart_count: 2 });
            assert.equal(b.timers.size, 0);
            assert.deepEqual(b.beacons().map((x) => x.ok), [1, 1]);
        });

        test('timeout after the POST reached the store: the cart is read again and the add is reported (ok = 1)', async () => {
            const b = withAdd();
            slowAdds(b);
            const p = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            await settle();
            assert.equal(adds(b).length, 1);
            b.fireTimers();
            assert.deepEqual(JSON.parse(await p), { ok: true, message: 'Added to the cart', cart_count: 1 });
            assert.equal(adds(b)[0].init.signal.aborted, true, 'the POST was aborted on our side');
            assert.deepEqual(b.beacons(), [{ t: 'mcp', tool: 'add_to_cart', ok: 1, n: 1 }]);
            assert.equal(b.timers.size, 0);
        });

        test('agent cancel after the POST: same check, never a plain "Cancelled"', async () => {
            const b = withAdd();
            slowAdds(b);
            const ac = new AbortController();
            const p = b.tools.get('add_to_cart').execute({ sku: '24-WB04' }, { signal: ac.signal });
            await settle();
            ac.abort();
            assert.equal(JSON.parse(await p).ok, true);
        });

        test('agent cancel before the POST: Cancelled and no POST', async () => {
            const b = withAdd({ storeOpts: { hang: ['section'] } });
            const ac = new AbortController();
            const p = b.tools.get('add_to_cart').execute({ sku: '24-WB04' }, { signal: ac.signal });
            await settle();
            ac.abort();
            assert.deepEqual(JSON.parse(await p), { ok: false, error: 'Cancelled' });
            await settle();
            assert.equal(adds(b).length, 0);
        });

        test('timeout after the POST and the second read hangs too: uncertain after 4 s more, beacon ok = 0', async () => {
            const b = withAdd();
            slowAdds(b, false);
            const route = b.store.route;
            let reads = 0;
            b.store.route = (url, init, sb) => {
                if (url.includes('/customer/section/load/') && ++reads === 2) {
                    return new Promise((resolve, reject) => init.signal.addEventListener('abort', () => reject(new Error('aborted'))));
                }
                return route(url, init, sb);
            };
            const p = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            await settle();
            b.fireTimers();
            await settle();
            assert.deepEqual([...b.timers.values()].map((t) => t.ms), [4000]);
            b.fireTimers();
            assert.deepEqual(JSON.parse(await p), { ok: false, uncertain: true, message: 'The product may have been added - check get_cart' });
            assert.equal(b.beacons()[0].ok, 0);
            assert.equal(b.timers.size, 0);
        });

        test('13 concurrent adds: every one reported, the reported adds match the cart', async () => {
            const b = withAdd({ storeOpts: { cart: fixture(site + '_cart_items_live') } });
            const rs = await Promise.all(Array.from({ length: 13 }, () => b.run('add_to_cart', { sku: '24-WB04' })));
            assert.equal(rs.filter((r) => r.json.ok === true).length, 13);
            assert.equal(b.store.cart.cart.items.find((i) => i.product_sku === '24-WB04').qty, 14);
            assert.equal(adds(b).length, 13);
        });

        test('a call that times out in the queue never looks up or posts, even when the queue frees up later', async () => {
            const b = withAdd();
            const pending = slowAdds(b);
            const p1 = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            await settle();
            const p2 = b.tools.get('add_to_cart').execute({ sku: 'MH01', options: { color: 49, size: 168 } });
            await settle();
            // only the queued call's timer fires
            const queued = Math.max(...b.timers.keys());
            const t = b.timers.get(queued);
            b.timers.delete(queued);
            t.fn();
            assert.deepEqual(JSON.parse(await p2), { ok: false, error: 'The store took too long to answer' });
            pending.shift()();
            assert.equal(JSON.parse(await p1).ok, true);
            await settle();
            assert.equal(adds(b).length, 1);
            assert.ok(!b.requests().some((r) => r.url.endsWith('/graphql') && r.init.body.includes('MH01')));
            assert.deepEqual(b.beacons().map((x) => x.ok).sort(), [0, 1]);
        });
    });

    describe(site + ': urlKey against the store base URL', () => {
        test('a URL on the store origin works even when the page is elsewhere; the page origin alone is not enough', async () => {
            const b = load({ site, href: 'https://other.example/page.html' });
            assert.equal((await b.run('get_product', { url: origin + '/push-it-messenger-bag.html' })).json.sku, '24-WB04');
            assert.equal((await b.run('get_product', { url: '/push-it-messenger-bag.html' })).json.sku, '24-WB04', 'relative to wm.b');
            const c = load({ site, href: 'https://other.example/page.html' });
            assert.match((await c.run('get_product', { url: 'https://other.example/push-it-messenger-bag.html' })).json.error, /give a sku/);
            assert.equal(c.requests().length, 0);
        });
    });
}

describe('call() always answers', () => {
    test('hostile Proxy arguments and throwing getters', async () => {
        const b = load({ wm: { t: ALL_TOOLS } });
        const proxy = new Proxy({}, { ownKeys() { throw new Error('trap'); }, get() { throw new Error('trap'); } });
        const getter = Object.defineProperty({}, 'sku', { enumerable: true, get() { throw new Error('getter'); } });
        for (const [tool, args] of [['add_to_cart', proxy], ['get_product', getter], ['search_products', proxy]]) {
            const raw = await b.tools.get(tool).execute(args);
            assert.deepEqual(JSON.parse(raw), { ok: false, error: 'Invalid input' }, tool);
        }
        assert.equal(b.beacons().length, 3);
        assert.equal(b.timers.size, 0);
    });

    test('a client whose signal getter throws, or a signal without removeEventListener', async () => {
        const b = load();
        const bad = Object.defineProperty({}, 'signal', { get() { throw new Error('x'); } });
        assert.deepEqual(JSON.parse(await b.tools.get('get_cart').execute({}, bad)), { ok: false, error: 'Invalid input' });
        let listener;
        const odd = { aborted: false, addEventListener: (type, fn) => { listener = fn; } };
        assert.equal(JSON.parse(await b.tools.get('get_cart').execute({}, { signal: odd })).count, 0);
        const hung = load({ storeOpts: { hang: ['section'] } });
        const p = hung.tools.get('get_cart').execute({}, { signal: odd });
        await flush();
        listener();
        assert.deepEqual(JSON.parse(await p), { ok: false, error: 'Cancelled' });
        const throwing = { get aborted() { throw new Error('y'); } };
        assert.deepEqual(JSON.parse(await b.tools.get('get_cart').execute({}, { signal: throwing })), { ok: false, error: 'Invalid input' });
    });

    test('blank strings are rejected by the schema check', async () => {
        const b = load({ wm: { t: ALL_TOOLS } });
        for (const [tool, args, re] of [['search_products', { query: ' ' }, /query must not be blank/], ['get_product', { sku: ' ' }, /sku must not be blank/],
            ['add_to_cart', { sku: '  ' }, /sku must not be blank/]]) {
            assert.match((await b.run(tool, args)).json.error, re);
        }
        assert.equal(b.requests().length, 0);
    });
});

describe('text(): more invisible characters and entities', () => {
    const named = (extra) => load({ storeOpts: { override: { graphql: () => ({ data: { products: { items: [Object.assign(
        { __typename: 'SimpleProduct', uid: 'MTQ=', sku: 'x', name: 'n', url_key: 'a', stock_status: 'IN_STOCK' }, extra)] } } }) } } });
    const name = async (value) => (await named({ name: value }).run('get_product', { sku: 'x' })).json.name;

    test('fillers, variation selectors, interlinear and musical format characters are removed', async () => {
        const hidden = [0x061c, 0x180e, 0x034f, 0xfe00, 0xfe0f, 0xe0100, 0xe01ef, 0xfff9, 0xfffb, 0x1d173, 0x1d17a, 0x115f, 0x3164, 0x2800,
            0xe0041, 0x202e, 0x200b];
        for (const c of hidden) {
            assert.equal(await name('A' + cp(c) + 'B'), 'A B', c.toString(16));
        }
        assert.equal(await name('A' + cp(0x1d172) + 'B'), 'A' + cp(0x1d172) + 'B', 'neighbouring musical symbol kept');
        assert.equal(await name('Caf' + cp(0xe9) + ' ' + cp(0x1f600)), 'Caf' + cp(0xe9) + ' ' + cp(0x1f600));
    });

    test('entity-encoded hidden characters are removed after decoding', async () => {
        assert.equal(await name('A&#x061C;B&#xFE0F;C&#x2800;D&#917760;E'), 'A B C D E');
    });

    test('surrogate numeric entities decode to nothing', async () => {
        const n = await name('a&#xD800;b&#56320;c&#xDBFF;');
        assert.equal(n, 'abc');
        assert.ok(!/[\uD800-\uDFFF]/.test(n));
    });

    test('common named entities decode; unknown ones stay as plain text', async () => {
        assert.equal(await name('&trade;&reg;&copy;&ndash;&mdash;&hellip;&euro;&pound;&lsquo;&rsquo;&ldquo;&rdquo;&amp;&nbsp;x'),
            cp(0x2122, 0xae, 0xa9, 0x2013, 0x2014, 0x2026, 0x20ac, 0xa3, 0x2018, 0x2019, 0x201c, 0x201d) + '& x');
        assert.equal(await name('&TRADE; &Euro;'), cp(0x2122) + ' ' + cp(0x20ac));
        assert.equal(await name('M&auml;dchen &constructor; &toString;'), 'M&auml;dchen &constructor; &toString;');
    });
});
