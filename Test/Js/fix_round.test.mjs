// Copyright © Panth Infotech. All rights reserved.
//
// Node 22 tests for the 1.3.0 fix round of view/frontend/web/js/webmcp.js: numeric-string cart values from the live
// section (C-1), beacon outcomes (C-2), add_to_cart success by count / subtotal / line qty (D2-1), refusal messages
// (D2-2, D2-3), cart line URLs (D8-3), product type (D1-S), URL suffix (D1-6), queued adds (D1-7), text hardening.
// *_cart_items_live.json were captured from hyva.test / luma.test guest carts on 2026-11-03 (cartId replaced).
// Run from the module root: node --test "Test/Js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { load, fixture, flush, SITES, ALL_TOOLS } from './harness.mjs';

const FK = 'AbCdEfGh12345678';
const SECTION = '/customer/section/load/?sections=cart&force_new_section_timestamp=true';

for (const site of ['hyva', 'luma']) {
    const { origin } = SITES[site];
    const live = () => fixture(site + '_cart_items_live');
    const withAdd = (o = {}) => load(Object.assign({ site, wm: { t: ALL_TOOLS }, cookie: 'form_key=' + FK }, o));
    const adds = (b) => b.requests().filter((r) => r.url.endsWith('/checkout/cart/add'));

    describe(site + ': C-1 numeric strings in the live cart section', () => {
        test('live section: prices and subtotal come as "52.0000" strings and are returned as numbers', async () => {
            assert.equal(typeof live().cart.subtotalAmount, 'string', 'fixture is the real string shape');
            const b = load({ site, storeOpts: { cart: live() } });
            const { json, raw } = await b.run('get_cart', {});
            assert.deepEqual(json, {
                items: [
                    { name: 'Chaz Kangeroo Hoodie', sku: 'MH01-M-Black', qty: 1, price: 52, url: origin + '/chaz-kangeroo-hoodie.html' },
                    { name: 'Push It Messenger Bag', sku: '24-WB04', qty: 1, price: 45, url: origin + '/push-it-messenger-bag.html' }
                ],
                subtotal: 97, count: 2,
                cart_url: origin + '/checkout/cart/', checkout_url: origin + '/checkout/'
            });
            for (const bad of ['SENTINEL', 'item_id', 'cartId', 'product_id', '3096', '3099', 'configure']) {
                assert.ok(!raw.includes(bad), bad);
            }
        });

        test('emptied live cart: subtotalAmount "0.0000" -> 0', async () => {
            const cart = live();
            cart.cart.items = [];
            cart.cart.summary_count = 0;
            cart.cart.subtotalAmount = '0.0000';
            const { json } = await load({ site, storeOpts: { cart } }).run('get_cart', {});
            assert.equal(json.subtotal, 0);
            assert.equal(json.count, 0);
        });

        test('only plain decimal strings are numbers', async () => {
            const cases = [['45.0000', 45], ['-1.5', -1.5], ['7', 7], ['', null], [' 5', null], ['1e3', null], ['0x10', null],
                ['NaN', null], ['Infinity', null], ['4,50', null], [true, null], [null, null], [Infinity, null], [3.25, 3.25]];
            for (const [value, want] of cases) {
                const b = load({ site, storeOpts: { override: { section: () => ({ cart: { items: [{ product_price_value: value, qty: 1 }] } }) } } });
                assert.equal((await b.run('get_cart', {})).json.items[0].price, want, JSON.stringify(value));
            }
        });

        test('search price as a numeric string', async () => {
            const f = fixture(site + '_search');
            f.data.products.items[0].price_range.minimum_price.final_price.value = '45.0000';
            const b = load({ site, storeOpts: { override: { graphql: () => f } } });
            assert.equal((await b.run('search_products', { query: 'bag' })).json[0].price, 45);
        });
    });

    describe(site + ': D2-1 add_to_cart success by count, subtotal or line qty', () => {
        test('use_qty = 0, the simple product already in the cart: count stays 2, qty 1 -> 2 => added', async () => {
            const b = withAdd({ storeOpts: { cart: live(), useQty: 0 } });
            const { json } = await b.run('add_to_cart', { sku: '24-WB04' });
            assert.deepEqual(json, { ok: true, message: 'Added to the cart', cart_count: 2 });
            assert.equal(b.store.cart.cart.items.find((i) => i.product_sku === '24-WB04').qty, 2);
            assert.equal(b.store.cart.cart.subtotalAmount, '142.0000');
            assert.deepEqual(b.beacons(), [{ t: 'mcp', tool: 'add_to_cart', ok: 1, n: 1 }]);
            assert.deepEqual(b.events, ['reload-customer-section-data']);
        });

        test('use_qty = 0, configurable child already in the cart (line sku MH01-M-Black, product_id 62) => added', async () => {
            const b = withAdd({ storeOpts: { cart: live(), useQty: 0 } });
            const { json } = await b.run('add_to_cart', { sku: 'MH01', qty: 2, options: { color: 49, size: 168 } });
            assert.deepEqual(json, { ok: true, message: 'Added to the cart', cart_count: 2 });
            assert.equal(b.store.cart.cart.items.find((i) => i.product_sku === 'MH01-M-Black').qty, 3);
        });

        test('use_qty = 1, item already in the cart: count 2 -> 3', async () => {
            const b = withAdd({ storeOpts: { cart: live() } });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json, { ok: true, message: 'Added to the cart', cart_count: 3 });
        });

        test('use_qty = 0, new line: count 2 -> 3', async () => {
            const cart = live();
            cart.cart.items = cart.cart.items.filter((i) => i.product_sku !== '24-WB04');
            cart.cart.summary_count = 1;
            cart.cart.subtotalAmount = '52.0000';
            const b = withAdd({ storeOpts: { cart, useQty: 0 } });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json, { ok: true, message: 'Added to the cart', cart_count: 2 });
        });

        // before / after sections given directly: each signal alone is enough, none of them = not added
        const sequence = (before, after) => withAdd({ storeOpts: { addMode: 'noop', override: { section: (() => {
            let n = 0;
            return () => ({ cart: n++ === 0 ? before : after });
        })() } } });
        const line = (sku, id, qty) => ({ product_sku: sku, product_id: id, qty, product_price_value: '45.0000' });

        test('only the subtotal rose (string amounts) => added', async () => {
            const b = sequence({ summary_count: 1, subtotalAmount: '45.0000', items: [] }, { summary_count: 1, subtotalAmount: '90.0000', items: [] });
            assert.equal((await b.run('add_to_cart', { sku: '24-WB04' })).json.ok, true);
        });

        test('only the matching line qty rose (subtotal hidden by the theme) => added', async () => {
            for (const [before, after] of [[line('24-WB04', '14', 1), line('24-WB04', '14', 2)], [line('24-WB04', '', 1), line('24-WB04', '', 3)],
                [line('OTHER-SKU', '14', 1), line('OTHER-SKU', '14', 2)]]) {
                const b = sequence({ summary_count: 1, items: [before] }, { summary_count: 1, items: [after] });
                assert.equal((await b.run('add_to_cart', { sku: '24-WB04' })).json.ok, true, JSON.stringify(after));
            }
        });

        test('nothing rose, or only another product\'s line changed while totals fell => not added', async () => {
            const b = sequence({ summary_count: 2, subtotalAmount: '90.0000', items: [line('24-WB04', '14', 1), line('X', '99', 1)] },
                { summary_count: 2, subtotalAmount: '90.0000', items: [line('24-WB04', '14', 1), line('X', '99', 1)] });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json, {
                ok: false, message: 'The store did not add the product. See the product page',
                url: origin + '/push-it-messenger-bag.html', cart_count: 2
            });
            const c = sequence({ summary_count: 2, subtotalAmount: '90', items: [line('X', '99', 2)] },
                { summary_count: 1, subtotalAmount: '45', items: [line('X', '99', 1)] });
            assert.equal((await c.run('add_to_cart', { sku: '24-WB04' })).json.ok, false);
        });
    });

    describe(site + ': D1-7 add_to_cart calls are queued', () => {
        test('two concurrent adds run one after the other and both are judged on their own change', async () => {
            const b = withAdd({ storeOpts: { cart: live(), useQty: 0 } });
            const [x, y] = await Promise.all([b.run('add_to_cart', { sku: '24-WB04' }),
                b.run('add_to_cart', { sku: 'MH01', options: { color: 49, size: 168 } })]);
            assert.equal(x.json.ok, true);
            assert.equal(y.json.ok, true);
            assert.deepEqual(b.requests().map((r) => r.url.replace(origin, '')), ['/graphql', SECTION, '/checkout/cart/add', SECTION,
                '/graphql', SECTION, '/checkout/cart/add', SECTION]);
        });

        test('a refused add next to a successful one is reported as not added (either order)', async () => {
            for (const first of ['MH01', '24-WB04']) {
                const b = withAdd({ storeOpts: { cart: live(), useQty: 0 } });
                const route = b.store.route;
                b.store.route = async (url, init, sb) => (url.endsWith('/checkout/cart/add') && new URLSearchParams(init.body).get('product') === '62'
                    ? { ok: true, status: 200, type: 'basic', json: async () => ({ backUrl: 'x' }) } : route(url, init, sb));
                const mh = { sku: 'MH01', options: { color: 49, size: 168 } };
                const wb = { sku: '24-WB04' };
                const rs = await Promise.all(first === 'MH01' ? [b.run('add_to_cart', mh), b.run('add_to_cart', wb)]
                    : [b.run('add_to_cart', wb), b.run('add_to_cart', mh)]);
                const [m, w] = first === 'MH01' ? rs : [rs[1], rs[0]];
                assert.equal(m.json.ok, false, first);
                assert.equal(m.json.message, 'The store did not add the product. Open the product page to choose options');
                assert.equal(w.json.ok, true, first);
                assert.deepEqual(b.beacons().map((x) => x.ok).sort(), [0, 1]);
            }
        });

        test('a failed add does not block the queue', async () => {
            const b = withAdd();
            const route = b.store.route;
            let n = 0;
            b.store.route = async (url, init, sb) => {
                if (url.endsWith('/checkout/cart/add') && n++ === 0) {
                    throw new TypeError('Failed to fetch');
                }
                return route(url, init, sb);
            };
            const [x, y] = await Promise.all([b.run('add_to_cart', { sku: '24-WB04' }), b.run('add_to_cart', { sku: '24-WB04' })]);
            assert.equal(x.json.ok, false);
            assert.equal(x.json.message, 'The store did not add the product. See the product page');
            assert.equal(y.json.ok, true);
        });

        test('a hung add is aborted; the queued add that timed out while waiting never posts', async () => {
            const b = withAdd({ storeOpts: { hang: ['add'] } });
            const p1 = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            for (let i = 0; i < 10 && !adds(b).length; i++) {
                await flush();
            }
            const p2 = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            await flush();
            assert.equal(adds(b).length, 1, 'second add waits for the first');
            b.fireTimers();
            assert.equal(JSON.parse(await p1).message, 'The store did not add the product. See the product page');
            assert.deepEqual(JSON.parse(await p2), { ok: false, error: 'The store took too long to answer' });
            for (let i = 0; i < 10; i++) {
                await flush();
            }
            assert.equal(adds(b).length, 1, 'the timed-out queued add never posted');
            assert.equal(b.requests().filter((r) => r.url.endsWith('/graphql')).length, 1, 'nor looked the product up');
        });
    });

    describe(site + ': C-2 beacon outcomes', () => {
        const ok = async (b, tool, args) => {
            await b.run(tool, args);
            return b.beacons().pop().ok;
        };

        test('read tools: not found and empty results are ok = 1', async () => {
            const b = load({ site });
            assert.equal(await ok(b, 'get_product', { sku: 'NOPE' }), 1);
            assert.equal(await ok(b, 'get_product', { url: origin + '/nope.html' }), 1);
            assert.equal(await ok(b, 'search_products', { query: 'nothing-matches' }), 1);
            assert.equal(await ok(b, 'get_cart', {}), 1);
        });

        test('read tools: real failures are ok = 0 (invalid input, HTTP, network, GraphQL error, timeout)', async () => {
            assert.equal(await ok(load({ site }), 'get_product', {}), 0);
            assert.equal(await ok(load({ site, storeOpts: { fail: { section: 500 } } }), 'get_cart', {}), 0);
            assert.equal(await ok(load({ site, storeOpts: { fail: { graphql: 'network' } } }), 'search_products', { query: 'bag' }), 0);
            assert.equal(await ok(load({ site, wm: { sc: 'bad' } }), 'get_product', { sku: 'MH01' }), 0);
            const t = load({ site, storeOpts: { hang: ['graphql'] } });
            const p = t.tools.get('get_product').execute({ sku: 'MH01' });
            await flush();
            t.fireTimers();
            await p;
            assert.equal(t.beacons()[0].ok, 0);
        });

        test('add_to_cart: ok = 1 only when the item was added', async () => {
            assert.equal(await ok(withAdd(), 'add_to_cart', { sku: '24-WB04' }), 1);
            assert.equal(await ok(withAdd(), 'add_to_cart', { sku: 'NOPE' }), 0, 'not found');
            assert.equal(await ok(withAdd(), 'add_to_cart', { sku: '24-WG080' }), 0, 'unsupported type (bundle)');
            assert.equal(await ok(withAdd(), 'add_to_cart', { sku: 'MH01' }), 0, 'options missing');
            assert.equal(await ok(withAdd({ storeOpts: { addMode: 'noop' } }), 'add_to_cart', { sku: '24-WB04' }), 0, 'refused by the store');
            const f = fixture(site + '_sku_wb04');
            f.data.products.items[0].stock_status = 'OUT_OF_STOCK';
            assert.equal(await ok(withAdd({ storeOpts: { override: { graphql: () => f } } }), 'add_to_cart', { sku: '24-WB04' }), 0, 'not available');
            assert.equal(await ok(withAdd({ storeOpts: { fail: { add: 'network' } } }), 'add_to_cart', { sku: '24-WB04' }), 0, 'network');
            assert.equal(await ok(withAdd(), 'add_to_cart', { sku: '24-WB04', qty: 0 }), 0, 'invalid input');
        });
    });

    describe(site + ': D2-2 / D2-3 messages', () => {
        test('store refusal: neutral message for simple and virtual, options message for configurable', async () => {
            for (const type of ['SimpleProduct', 'VirtualProduct']) {
                const f = fixture(site + '_sku_wb04');
                f.data.products.items[0].__typename = type;
                const b = withAdd({ storeOpts: { addMode: 'noop', override: { graphql: () => f } } });
                assert.equal((await b.run('add_to_cart', { sku: '24-WB04' })).json.message, 'The store did not add the product. See the product page', type);
            }
            const c = withAdd({ storeOpts: { addMode: 'noop' } });
            assert.equal((await c.run('add_to_cart', { sku: 'MH01', options: { color: 49, size: 168 } })).json.message,
                'The store did not add the product. Open the product page to choose options');
        });

        test('bundle / grouped and missing configurable options: open the product page to choose options', async () => {
            for (const args of [{ sku: '24-WG080' }, { sku: '24-WG085_Group' }, { sku: 'MH01', options: { color: 49 } }]) {
                assert.equal((await withAdd().run('add_to_cart', args)).json.message, 'Open the product page to choose options', args.sku);
            }
        });

        test('not found / not available', async () => {
            assert.deepEqual((await withAdd().run('add_to_cart', { sku: 'NOPE' })).json, { ok: false, error: 'Product not found or not available' });
            const f = fixture(site + '_sku_wb04');
            f.data.products.items[0].stock_status = 'OUT_OF_STOCK';
            const b = withAdd({ storeOpts: { override: { graphql: () => f } } });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json,
                { ok: false, message: 'Product not found or not available', url: origin + '/push-it-messenger-bag.html' });
            assert.equal(adds(b).length, 0);
        });
    });

    describe(site + ': D8-3 cart line URLs, D1-S product type', () => {
        test('cart line url is the (parent) product page; non-http values are dropped', async () => {
            const cart = live();
            cart.cart.items[1].product_url = 'javascript:alert(1)';
            delete cart.cart.items[0].product_url;
            const { json } = await load({ site, storeOpts: { cart } }).run('get_cart', {});
            assert.deepEqual(json.items.map((i) => i.url), [null, null]);
            const { json: full } = await load({ site, storeOpts: { cart: live() } }).run('get_cart', {});
            const child = full.items.find((i) => i.sku === 'MH01-M-Black');
            assert.equal(child.url, origin + '/chaz-kangeroo-hoodie.html');
            // the agent can look the parent up from that url
            const b = load({ site, storeOpts: { override: { graphql: (req) => (req.variables.v === 'chaz-kangeroo-hoodie'
                ? fixture(site + '_sku_mh01') : fixture(site + '_search_empty')) } } });
            assert.equal((await b.run('get_product', { url: child.url })).json.sku, 'MH01');
        });

        test('get_product returns type and add_to_cart_supported', async () => {
            const want = { '24-WB04': ['simple', true], MH01: ['configurable', true], '24-WG080': ['bundle', false], '24-WG085_Group': ['grouped', false] };
            for (const [sku, [type, can]] of Object.entries(want)) {
                const { json } = await withAdd().run('get_product', { sku });
                assert.equal(json.type, type, sku);
                assert.equal(json.add_to_cart_supported, can, sku);
                const off = await load({ site }).run('get_product', { sku });
                assert.equal(off.json.add_to_cart_supported, false, 'add_to_cart not enabled: ' + sku);
            }
            const f = fixture(site + '_sku_wb04');
            f.data.products.items[0].__typename = 'VirtualProduct';
            assert.deepEqual((await withAdd({ storeOpts: { override: { graphql: () => f } } }).run('get_product', { sku: 'x' })).json.type, 'virtual');
        });
    });

    describe(site + ': D1-6 URL suffix', () => {
        const seen = (graphql) => {
            const keys = [];
            const b = load({ site, storeOpts: { override: { graphql: (req) => {
                if ('v' in req.variables && req.query.includes('url_key:')) {
                    keys.push(req.variables.v);
                }
                return graphql(req);
            } } } });
            return { b, keys };
        };
        const answer = (suffix) => () => ({ data: { products: { items: [{ __typename: 'SimpleProduct', uid: 'MTQ=', sku: 'A', name: 'A',
            url_key: 'a', url_suffix: suffix }] } } });

        test('before any product answer only .html / .htm are removed', async () => {
            const { b, keys } = seen(() => ({ data: { products: { items: [] } } }));
            for (const u of ['/item-2.0', '/item.html', '/item.HTM', '/item.php', '/x.html/']) {
                await b.run('get_product', { url: origin + u });
            }
            assert.deepEqual(keys, ['item-2.0', 'item', 'item', 'item.php', 'x']);
        });

        test('after a product answer the store suffix from GraphQL is used', async () => {
            const { b, keys } = seen(answer('.php'));
            await b.run('search_products', { query: 'bag' });
            await b.run('get_product', { url: origin + '/item.php' });
            await b.run('get_product', { url: origin + '/item.html' });
            assert.deepEqual(keys, ['item', 'item.html']);
            const empty = seen(answer(''));
            await empty.b.run('get_product', { sku: 'A' });
            await empty.b.run('get_product', { url: origin + '/item-2.0.html' });
            assert.deepEqual(empty.keys, ['item-2.0.html'], 'store without suffix');
            const html = seen(answer('.html'));
            await html.b.run('get_product', { sku: 'A' });
            await html.b.run('get_product', { url: origin + '/gear/item-2.0.html' });
            assert.deepEqual(html.keys, ['item-2.0']);
        });
    });
}

describe('text hardening (D1-1 .. D1-5) and registration (D1-8, D9-7)', () => {
    const named = (extra) => load({ wm: { t: ALL_TOOLS }, storeOpts: { override: { graphql: () => ({ data: { products: { items: [Object.assign(
        { __typename: 'SimpleProduct', uid: 'MTQ=', sku: 'x', name: 'n', url_key: 'a', stock_status: 'IN_STOCK' }, extra)] } } }) } } });

    test('entity-encoded bidi / zero-width characters are removed too', async () => {
        const { json } = await named({ name: 'A&#x202E;B&#8203;C&#xFEFF;D&#173;E' }).run('get_product', { sku: 'x' });
        assert.ok(!/[\u200b-\u200f\u202a-\u202e\ufeff\u00ad]/.test(json.name), JSON.stringify(json.name));
        assert.match(json.name, /^A ?B ?C ?D ?E$/);
    });

    test('double-encoded markup stays text without angle brackets', async () => {
        const { json } = await named({ short_description: { html: '&amp;lt;b&amp;gt;x &lt;script&gt;alert(1)&lt;/script&gt; a < b > c' } })
            .run('get_product', { sku: 'x' });
        assert.ok(!/[<>]/.test(json.short_description), json.short_description);
    });

    test('many unclosed <script openers stay fast', async () => {
        const s = Date.now();
        await named({ short_description: { html: '<script'.repeat(30000) } }).run('get_product', { sku: 'x' });
        await named({ name: '<style>'.repeat(30000) + '&lt;'.repeat(30000) }).run('get_product', { sku: 'x' });
        assert.ok(Date.now() - s < 300, (Date.now() - s) + ' ms');
    });

    test('values per option are capped at 100, options at 20', async () => {
        const values = Array.from({ length: 150 }, (_, i) => ({ value_index: i, label: 'v' + i }));
        const { json } = await named({ __typename: 'ConfigurableProduct', configurable_options: Array.from({ length: 30 },
            (_, j) => ({ attribute_uid: 'OTM=', attribute_code: 'c' + j, label: 'L', values })) }).run('get_product', { sku: 'x' });
        assert.equal(json.options.length, 20);
        assert.ok(json.options.every((o) => o.values.length === 100));
    });

    test('provideContext returning a rejected promise or a throwing thenable causes no unhandled rejection', async () => {
        const seen = [];
        const h = (e) => seen.push(String(e));
        process.on('unhandledRejection', h);
        const { source } = await import('./harness.mjs');
        const vm = await import('node:vm');
        for (const make of [() => Promise.reject(new Error('x')), () => ({ then: () => { throw new Error('y'); } }),
            () => ({ then: (a, r) => r(new Error('z')) })]) {
            const sb = {
                document: { getElementById: () => ({ textContent: JSON.stringify({ u: 'https://hyva.test/c', wm: { t: ['get_cart'], b: 'https://hyva.test/', k: 0 } }) }),
                    modelContext: { provideContext: make } },
                navigator: {}, location: new URL('https://hyva.test/'), AbortController, fetch: () => Promise.resolve(), setTimeout, clearTimeout
            };
            sb.window = sb;
            vm.default.runInNewContext(source, sb);
        }
        await new Promise((r) => setTimeout(r, 20));
        process.off('unhandledRejection', h);
        assert.deepEqual(seen, []);
    });

    test('add_to_cart description names simple, virtual or configurable; get_cart lists the url', () => {
        const b = load({ wm: { t: ALL_TOOLS } });
        assert.match(b.tools.get('add_to_cart').description, /simple, virtual or configurable product/);
        assert.match(b.tools.get('get_cart').description, /\{name, sku, qty, price, url\}/);
    });
});
