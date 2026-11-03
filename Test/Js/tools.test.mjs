// Copyright © Panth Infotech. All rights reserved.
//
// Node 22 tests for the read tools of view/frontend/web/js/webmcp.js: search_products, get_product, get_cart.
// Each runs against Hyva-like (hyva.test, Store: default) and Luma-like (luma.test, Store: luma) fixtures.
// Run from the module root: node --test "Test/Js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { load, fixture, flush, SITES, plain } from './harness.mjs';

const SEARCH_RE = /^query\(\$q:String!,\$n:Int!\)\{products\(search:\$q,pageSize:\$n\)\{items\{/;

function graphqlCall(b, i = 0) {
    const c = b.requests().filter((r) => r.url.endsWith('/graphql'))[i];
    return { url: c.url, init: c.init, body: JSON.parse(c.init.body) };
}

for (const site of ['hyva', 'luma']) {
    const { origin, store } = SITES[site];

    describe(site + ': search_products', () => {
        test('request: POST same-origin GraphQL with the Store header and variables only', async () => {
            const b = load({ site });
            await b.run('search_products', { query: '  bag ', limit: 2 });
            assert.equal(b.requests().length, 1);
            const { url, init, body } = graphqlCall(b);
            assert.equal(url, origin + '/graphql');
            assert.equal(init.method, 'POST');
            assert.equal(init.credentials, 'same-origin');
            assert.deepEqual(init.headers, { 'Content-Type': 'application/json', Store: store });
            assert.ok(init.signal && typeof init.signal.aborted === 'boolean', 'signal passed');
            assert.deepEqual(body.variables, { q: 'bag', n: 2 });
            assert.match(body.query, SEARCH_RE);
            for (const f of ['__typename', 'uid', 'sku', 'name', 'url_key', 'url_suffix', 'stock_status',
                'price_range{minimum_price{final_price{value currency}}}', 'small_image{url label}']) {
                assert.ok(body.query.includes(f), f);
            }
            assert.ok(!/\bid\b/.test(body.query.replace(/uid|attribute_uid/g, '')), 'deprecated id field not requested');
            assert.ok(!body.query.includes('bag'), 'input never concatenated into the query');
        });

        test('injection-looking input stays a variable', async () => {
            const b = load({ site });
            const q = '"){customer{email}}#';
            await b.run('search_products', { query: q });
            const { body } = graphqlCall(b);
            assert.equal(body.variables.q, q);
            assert.ok(!body.query.includes('customer'));
        });

        test('default limit = max results', async () => {
            const b = load({ site, wm: { n: 7 } });
            await b.run('search_products', { query: 'bag' });
            assert.equal(graphqlCall(b).body.variables.n, 7);
        });

        test('result mapping', async () => {
            const b = load({ site });
            const { json } = await b.run('search_products', { query: 'bag' });
            assert.equal(json.length, 3);
            assert.deepEqual(json[0], {
                name: 'Push It Messenger Bag',
                sku: '24-WB04',
                url: origin + '/push-it-messenger-bag.html',
                price: 45,
                currency: 'USD',
                in_stock: true,
                image: fixture(site + '_search').data.products.items[0].small_image.url
            });
            for (const p of json) {
                assert.deepEqual(Object.keys(p), ['name', 'sku', 'url', 'price', 'currency', 'in_stock', 'image']);
                assert.ok(p.url.startsWith(origin + '/'));
                assert.ok(p.image.startsWith(origin + '/media/'));
            }
        });

        test('no match -> []', async () => {
            const b = load({ site });
            const { raw } = await b.run('search_products', { query: 'zzqqxx' });
            assert.equal(raw, '[]');
            assert.deepEqual(b.beacons()[0], { t: 'mcp', tool: 'search_products', ok: 1, n: 1 });
        });

        test('wrong Store header: HTTP 200 with "errors" -> error, not an empty list', async () => {
            const b = load({ site, wm: { sc: 'nosuchstore' } });
            const { json } = await b.run('search_products', { query: 'bag' });
            assert.deepEqual(json, { ok: false, error: 'The store could not run this query' });
            assert.equal(b.beacons()[0].ok, 0);
            assert.ok(!JSON.stringify(json).includes('nosuchstore'), 'server message not echoed');
        });

        test('partial data with errors is still an error', async () => {
            const b = load({ site, storeOpts: { override: { graphql: () => ({
                data: { products: { items: fixture(site + '_search').data.products.items } },
                errors: [{ message: 'Some field failed' }]
            }) } } });
            assert.equal((await b.run('search_products', { query: 'bag' })).json.ok, false);
        });

        test('odd answers: null data, missing products, non-object, items not an array', async () => {
            for (const answer of [{ data: null }, { data: {} }, 'null', [1], { data: { products: null } }]) {
                const b = load({ site, storeOpts: { override: { graphql: () => answer } } });
                assert.equal((await b.run('search_products', { query: 'bag' })).json.ok, false, JSON.stringify(answer));
            }
            const b = load({ site, storeOpts: { override: { graphql: () => ({ data: { products: { items: null } } }) } } });
            assert.equal((await b.run('search_products', { query: 'bag' })).raw, '[]');
        });

        test('HTTP errors and network errors', async () => {
            const http = load({ site, storeOpts: { fail: { graphql: 500 } } });
            assert.deepEqual((await http.run('search_products', { query: 'bag' })).json,
                { ok: false, error: 'The store answered with HTTP 500' });
            const net = load({ site, storeOpts: { fail: { graphql: 'network' } } });
            assert.deepEqual((await net.run('search_products', { query: 'bag' })).json,
                { ok: false, error: 'The store could not be reached' });
        });

        test('HTML stripping, entities, length limits, junk values', async () => {
            const items = [{
                __typename: 'SimpleProduct', uid: 'MTQ=', sku: '<b>SKU</b>-' + 'x'.repeat(100),
                name: '<script>alert(1)</script><p>Big &amp; <em>Bold</em>&nbsp;&quot;Bag&quot; &#8364;5 &#x41;</p>' + 'n'.repeat(300),
                url_key: 'big bag/../x', url_suffix: null, stock_status: 'OUT_OF_STOCK',
                price_range: { minimum_price: { final_price: { value: 'NaN', currency: 'US DOLLARS' } } },
                small_image: { url: 'javascript:alert(1)', label: 'x' }
            }, {
                __typename: 'SimpleProduct', sku: 'B', name: null, url_key: '', stock_status: 'IN_STOCK',
                price_range: null, small_image: null
            }, 'junk', null];
            const b = load({ site, storeOpts: { override: { graphql: () => ({ data: { products: { items } } }) } } });
            const { json } = await b.run('search_products', { query: 'bag' });
            assert.equal(json.length, 2);
            const [p, q] = json;
            assert.ok(p.name.startsWith('Big & Bold "Bag" €5 A'));
            assert.ok(!p.name.includes('alert') && !p.name.includes('<'));
            assert.ok(p.name.length <= 200);
            assert.ok(p.sku.length <= 64 && !p.sku.includes('<'));
            assert.equal(p.url, origin + '/big%20bag%2F..%2Fx');
            assert.equal(p.price, null);
            assert.equal(p.currency, 'US');
            assert.equal(p.in_stock, false);
            assert.equal(p.image, null);
            assert.deepEqual(q, { name: '', sku: 'B', url: null, price: null, currency: null, in_stock: true, image: null });
        });

        test('never more than max results even if the store returns more', async () => {
            const many = Array.from({ length: 30 }, (_, i) => ({ sku: 'S' + i, name: 'N' + i }));
            const b = load({ site, wm: { n: 5 }, storeOpts: { override: { graphql: () => ({ data: { products: { items: many } } }) } } });
            assert.equal((await b.run('search_products', { query: 'bag' })).json.length, 5);
        });
    });

    describe(site + ': get_product', () => {
        test('by sku (simple): request and mapping', async () => {
            const b = load({ site });
            const { json } = await b.run('get_product', { sku: ' 24-WB04 ' });
            const { body, init } = graphqlCall(b);
            assert.deepEqual(init.headers, { 'Content-Type': 'application/json', Store: store });
            assert.deepEqual(body.variables, { v: '24-WB04' });
            assert.match(body.query, /^query\(\$v:String!\)\{products\(filter:\{sku:\{eq:\$v\}\},pageSize:1\)\{items\{/);
            assert.ok(body.query.includes('short_description{html}'));
            assert.ok(body.query.includes('... on ConfigurableProduct{configurable_options{attribute_uid attribute_code label values{value_index label}}}'));
            assert.deepEqual(json, {
                name: 'Push It Messenger Bag', sku: '24-WB04', url: origin + '/push-it-messenger-bag.html', price: 45,
                currency: 'USD', in_stock: true, image: fixture(site + '_sku_wb04').data.products.items[0].small_image.url,
                type: 'simple', add_to_cart_supported: false,
                short_description: fixture(site + '_sku_wb04').data.products.items[0].short_description.html
                    .replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 600).trim()
            });
            assert.equal(typeof json.short_description, 'string');
            assert.ok(!('options' in json));
        });

        test('configurable: options with attribute_code, label, values', async () => {
            const b = load({ site });
            const { json } = await b.run('get_product', { sku: 'MH01' });
            assert.equal(json.name, 'Chaz Kangeroo Hoodie');
            assert.equal(json.short_description, '');
            assert.deepEqual(json.options.map((o) => o.attribute_code), ['color', 'size']);
            assert.deepEqual(json.options[0], {
                attribute_code: 'color', label: 'Color',
                values: [{ label: 'Black', value_index: 49 }, { label: 'Gray', value_index: 52 }, { label: 'Orange', value_index: 56 }]
            });
            assert.deepEqual(json.options[1].values.map((v) => v.value_index), [166, 167, 168, 169, 170]);
            assert.ok(!JSON.stringify(json).includes('attribute_uid'), 'internal uids not exposed');
        });

        test('by URL: last segment without suffix, query/hash ignored, category path ok, relative ok', async () => {
            for (const url of [origin + '/push-it-messenger-bag.html', origin + '/gear/bags/push-it-messenger-bag.html?x=1#top',
                '/push-it-messenger-bag.html', origin + '/push-it-messenger-bag/', origin + '/push-it-messenger-bag']) {
                const b = load({ site });
                const { json } = await b.run('get_product', { url });
                assert.equal(json.sku, '24-WB04', url);
                const { body } = graphqlCall(b);
                assert.deepEqual(body.variables, { v: 'push-it-messenger-bag' }, url);
                assert.match(body.query, /filter:\{url_key:\{eq:\$v\}\},pageSize:1/);
            }
        });

        test('sku wins over url', async () => {
            const b = load({ site });
            await b.run('get_product', { sku: 'MH01', url: origin + '/push-it-messenger-bag.html' });
            assert.deepEqual(graphqlCall(b).body.variables, { v: 'MH01' });
            assert.ok(graphqlCall(b).body.query.includes('filter:{sku:{eq:$v}}'));
        });

        test('other origin URL: no request', async () => {
            const b = load({ site });
            const { json } = await b.run('get_product', { url: 'https://evil.example/push-it-messenger-bag.html' });
            assert.equal(json.ok, false);
            assert.equal(b.requests().length, 0);
        });

        test('not found', async () => {
            const b = load({ site });
            assert.deepEqual((await b.run('get_product', { sku: 'NOPE' })).json, { ok: false, error: 'Product not found or not available' });
            assert.deepEqual((await b.run('get_product', { url: origin + '/nope.html' })).json, { ok: false, error: 'Product not found or not available' });
        });

        test('short description: HTML stripped, <= 600 chars, null-safe', async () => {
            const long = '<div data-content-type="row"><p>Line&nbsp;one</p><style>.x{}</style><ul><li>Two</li></ul>' +
                'y'.repeat(900) + '</div>';
            for (const [sd, want] of [[{ html: long }, null], [null, ''], [{ html: null }, ''], [{}, '']]) {
                const b = load({ site, storeOpts: { override: { graphql: () => ({ data: { products: { items: [{
                    __typename: 'SimpleProduct', uid: 'MTQ=', sku: 'A', name: 'A', short_description: sd
                }] } } }) } } });
                const { json } = await b.run('get_product', { sku: 'A' });
                if (want === null) {
                    assert.ok(json.short_description.startsWith('Line one Two yyy'));
                    assert.ok(json.short_description.length <= 600);
                    assert.ok(!json.short_description.includes('<') && !json.short_description.includes('.x{}'));
                } else {
                    assert.equal(json.short_description, want);
                }
            }
        });

        test('wrong Store header -> error', async () => {
            const b = load({ site, wm: { sc: 'x' } });
            assert.equal((await b.run('get_product', { sku: 'MH01' })).json.ok, false);
        });
    });

    describe(site + ': get_cart', () => {
        test('request: GET section load, same-origin, X-Requested-With, nothing else', async () => {
            const b = load({ site });
            await b.run('get_cart', {});
            assert.equal(b.requests().length, 1);
            const c = b.requests()[0];
            assert.equal(c.url, origin + '/customer/section/load/?sections=cart&force_new_section_timestamp=true');
            assert.equal(c.init.method, 'GET');
            assert.equal(c.init.credentials, 'same-origin');
            assert.deepEqual(c.init.headers, { 'X-Requested-With': 'XMLHttpRequest' });
            assert.equal(c.init.body, undefined);
        });

        test('empty cart (captured)', async () => {
            const b = load({ site });
            const { json } = await b.run('get_cart', {});
            assert.deepEqual(json, {
                items: [], subtotal: 0, count: 0,
                cart_url: origin + '/checkout/cart/', checkout_url: origin + '/checkout/'
            });
        });

        test('cart with items: product lines only, no ids or personal data', async () => {
            const b = load({ site, storeOpts: { cart: fixture(site + '_cart_items.synthetic') } });
            const { json, raw } = await b.run('get_cart', {});
            assert.deepEqual(json, {
                items: [
                    { name: 'Push It Messenger Bag', sku: '24-WB04', qty: 2, price: 45, url: origin + '/push-it-messenger-bag.html' },
                    { name: 'Chaz Kangeroo Hoodie', sku: 'MH01-M-Black', qty: 1, price: 52, url: origin + '/chaz-kangeroo-hoodie.html' }
                ],
                subtotal: 142, count: 3,
                cart_url: origin + '/checkout/cart/', checkout_url: origin + '/checkout/'
            });
            for (const bad of ['SENTINEL', 'example.test', 'item_id', 'cartId', 'configure', '901', 'website_id', 'storeId', 'product_id']) {
                assert.ok(!raw.includes(bad), bad);
            }
        });

        test('product_name entities decoded, HTML stripped, long names clipped', async () => {
            const cart = fixture(site + '_cart_items.synthetic');
            cart.cart.items[0].product_name = 'Women&#039;s &quot;Tee&quot; &amp; <b>Co</b> ' + 'z'.repeat(300);
            const b = load({ site, storeOpts: { cart } });
            const name = (await b.run('get_cart', {})).json.items[0].name;
            assert.ok(name.startsWith('Women\'s "Tee" & Co zz'));
            assert.ok(name.length <= 200);
        });

        test('missing keys / theme overrides: zeros and [] , never throws', async () => {
            for (const section of [{}, { cart: null }, { cart: [] }, { cart: { items: 'x', summary_count: 'three', subtotalAmount: 'a' } }, { cart: { summary_count: '1e3', subtotalAmount: ' 5' } },
                { cart: { items: [null, 7, { qty: 'two' }] } }, null]) {
                const b = load({ site, storeOpts: { override: { section: () => section } } });
                const { json } = await b.run('get_cart', {});
                assert.equal(json.count, 0, JSON.stringify(section));
                assert.equal(json.subtotal, 0);
                assert.ok(Array.isArray(json.items));
                assert.ok(json.items.every((i) => i.qty === null || typeof i.qty === 'number'));
            }
        });

        test('at most 100 lines', async () => {
            const items = Array.from({ length: 150 }, (_, i) => ({ product_name: 'P' + i, product_sku: 'S' + i, qty: 1, product_price_value: 1 }));
            const b = load({ site, storeOpts: { override: { section: () => ({ cart: { items, summary_count: 150, subtotalAmount: 150 } }) } } });
            const { json } = await b.run('get_cart', {});
            assert.equal(json.items.length, 100);
            assert.equal(json.count, 150);
        });

        test('HTTP error / non-JSON answer', async () => {
            const b = load({ site, storeOpts: { fail: { section: 503 } } });
            assert.deepEqual((await b.run('get_cart', {})).json, { ok: false, error: 'The store answered with HTTP 503' });
            const c = load({ site, storeOpts: { override: { section: () => '<html>' } } });
            c.store.route = async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('bad json'); } });
            assert.deepEqual((await c.run('get_cart', {})).json, { ok: false, error: 'The store could not be reached' });
        });
    });

    describe(site + ': timeout and abort', () => {
        test('8 s timeout aborts the request and resolves with an error', async () => {
            const b = load({ site, storeOpts: { hang: ['graphql'] } });
            const p = b.tools.get('search_products').execute({ query: 'bag' });
            await flush();
            const timer = [...b.timers.values()][0];
            assert.equal(timer.ms, 8000);
            const signal = graphqlCall(b).init.signal;
            assert.equal(signal.aborted, false);
            b.fireTimers();
            assert.deepEqual(JSON.parse(await p), { ok: false, error: 'The store took too long to answer' });
            assert.equal(signal.aborted, true, 'fetch aborted');
            assert.deepEqual(b.beacons(), [{ t: 'mcp', tool: 'search_products', ok: 0, n: 1 }]);
        });

        test('agent signal aborted mid-call', async () => {
            const b = load({ site, storeOpts: { hang: ['section'] } });
            const agent = new AbortController();
            const p = b.tools.get('get_cart').execute({}, { signal: agent.signal });
            await flush();
            const signal = b.requests()[0].init.signal;
            agent.abort();
            assert.deepEqual(JSON.parse(await p), { ok: false, error: 'Cancelled' });
            assert.equal(signal.aborted, true);
            assert.equal(b.timers.size, 0, 'timer cleared');
            assert.equal(b.beacons().length, 1);
        });

        test('agent signal already aborted: no request', async () => {
            const b = load({ site });
            const agent = new AbortController();
            agent.abort();
            const { json } = await b.run('get_cart', {}, { signal: agent.signal });
            assert.deepEqual(json, { ok: false, error: 'Cancelled' });
            assert.equal(b.requests().length, 0);
        });

        test('timer cleared and abort listener removed after a normal call', async () => {
            const b = load({ site });
            const agent = new AbortController();
            let removed = 0;
            const orig = agent.signal.removeEventListener.bind(agent.signal);
            agent.signal.removeEventListener = (...a) => { removed += 1; return orig(...a); };
            await b.run('get_cart', {}, { signal: agent.signal });
            assert.equal(b.timers.size, 0);
            assert.equal(removed, 1);
            agent.abort();
            assert.equal(b.beacons().length, 1, 'late abort changes nothing');
        });
    });
}
