// Copyright © Panth Infotech. All rights reserved.
//
// Node 22 tests for add_to_cart in view/frontend/web/js/webmcp.js: product types, form key sources,
// the exact cart/add request, success by cart count, mini cart refresh, never navigating or checking out.
// Run from the module root: node --test "Test/Js/*.test.mjs"
import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { load, fixture, flush, SITES, ALL_TOOLS, plain } from './harness.mjs';

const FK = 'AbCdEfGh12345678';

function addCall(b) {
    return b.requests().find((r) => r.url.endsWith('/checkout/cart/add'));
}

function form(b) {
    return Object.fromEntries(new URLSearchParams(addCall(b).init.body));
}

for (const site of ['hyva', 'luma']) {
    const { origin } = SITES[site];
    const withAdd = (o = {}) => load(Object.assign({ site, wm: { t: ALL_TOOLS }, cookie: 'form_key=' + FK }, o));

    describe(site + ': add_to_cart', () => {
        test('not registered unless enabled', () => {
            assert.ok(!load({ site }).tools.has('add_to_cart'));
            assert.ok(withAdd().tools.has('add_to_cart'));
        });

        test('simple product: request sequence and exact form post', async () => {
            const b = withAdd();
            const { json } = await b.run('add_to_cart', { sku: '24-WB04', qty: 2 });
            assert.deepEqual(json, { ok: true, message: 'Added to the cart', cart_count: 2 });
            assert.deepEqual(b.requests().map((r) => r.url.replace(origin, '')), [
                '/graphql',
                '/customer/section/load/?sections=cart&force_new_section_timestamp=true',
                '/checkout/cart/add',
                '/customer/section/load/?sections=cart&force_new_section_timestamp=true'
            ]);
            const gq = JSON.parse(b.requests()[0].init.body);
            assert.deepEqual(gq.variables, { v: '24-WB04' });
            assert.ok(gq.query.includes('__typename') && gq.query.includes(' uid '));
            const add = addCall(b);
            assert.equal(add.init.method, 'POST');
            assert.equal(add.init.credentials, 'same-origin');
            assert.equal(add.init.redirect, 'manual');
            assert.deepEqual(add.init.headers, {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            });
            assert.ok(add.init.signal);
            assert.equal(add.init.body, 'product=14&qty=2&form_key=' + FK);
            assert.deepEqual(b.beacons(), [{ t: 'mcp', tool: 'add_to_cart', ok: 1, n: 1 }]);
        });

        test('qty defaults to 1', async () => {
            const b = withAdd();
            await b.run('add_to_cart', { sku: '24-WB04' });
            assert.equal(form(b).qty, '1');
        });

        test('configurable product: super_attribute from decoded attribute_uid', async () => {
            const b = withAdd();
            const { json } = await b.run('add_to_cart', { sku: 'MH01', options: { size: 168, color: 49 } });
            assert.equal(json.ok, true);
            assert.deepEqual(form(b), {
                product: '62', qty: '1', 'super_attribute[93]': '49', 'super_attribute[146]': '168', form_key: FK
            });
        });

        test('configurable product: missing, unknown or invalid option values -> open the product page, no post', async () => {
            for (const options of [undefined, {}, { color: 49 }, { color: 49, size: 999 }, { colour: 49, size: 168 }]) {
                const b = withAdd();
                const { json } = await b.run('add_to_cart', options ? { sku: 'MH01', options } : { sku: 'MH01' });
                assert.deepEqual(json, {
                    ok: false, message: 'Open the product page to choose options', url: origin + '/chaz-kangeroo-hoodie.html'
                }, JSON.stringify(options));
                assert.equal(addCall(b), undefined);
                assert.equal(b.beacons()[0].ok, 0);
            }
        });

        test('configurable product with a broken attribute_uid or no options -> refused', async () => {
            for (const mutate of [(p) => { p.configurable_options[0].attribute_uid = 'Y29sb3I='; },
                (p) => { p.configurable_options = []; }, (p) => { delete p.configurable_options; },
                (p) => { p.configurable_options[1].values = null; }]) {
                const f = fixture(site + '_sku_mh01');
                mutate(f.data.products.items[0]);
                const b = withAdd({ storeOpts: { override: { graphql: () => f } } });
                const { json } = await b.run('add_to_cart', { sku: 'MH01', options: { color: 49, size: 168 } });
                assert.equal(json.ok, false);
                assert.equal(json.message, 'Open the product page to choose options');
                assert.equal(addCall(b), undefined);
            }
        });

        test('bundle and grouped (captured) and other types -> open the product page', async () => {
            for (const [sku, url] of [['24-WG080', '/sprite-yoga-companion-kit.html'], ['24-WG085_Group', '/set-of-sprite-yoga-straps.html']]) {
                const b = withAdd();
                const { json } = await b.run('add_to_cart', { sku });
                assert.deepEqual(json, { ok: false, message: 'Open the product page to choose options', url: origin + url });
                assert.equal(addCall(b), undefined);
                assert.equal(b.requests().length, 1, 'only the product lookup');
            }
            for (const type of ['DownloadableProduct', 'GiftCardProduct', undefined]) {
                const f = fixture(site + '_sku_wb04');
                f.data.products.items[0].__typename = type;
                const b = withAdd({ storeOpts: { override: { graphql: () => f } } });
                assert.equal((await b.run('add_to_cart', { sku: '24-WB04' })).json.ok, false, String(type));
                assert.equal(addCall(b), undefined);
            }
        });

        test('virtual product is allowed', async () => {
            const f = fixture(site + '_sku_wb04');
            f.data.products.items[0].__typename = 'VirtualProduct';
            const b = withAdd({ storeOpts: { override: { graphql: () => f } } });
            assert.equal((await b.run('add_to_cart', { sku: '24-WB04' })).json.ok, true);
        });

        test('out of stock -> no post', async () => {
            const f = fixture(site + '_sku_wb04');
            f.data.products.items[0].stock_status = 'OUT_OF_STOCK';
            const b = withAdd({ storeOpts: { override: { graphql: () => f } } });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json,
                { ok: false, message: 'Product not found or not available', url: origin + '/push-it-messenger-bag.html' });
            assert.equal(addCall(b), undefined);
        });

        test('uid that does not decode to a numeric id -> error, no post', async () => {
            for (const uid of ['bm90LWFuLWlk', '!!!', '', 'MA==', 'MTIzNDU2Nzg5MDEy', null]) {
                const f = fixture(site + '_sku_wb04');
                f.data.products.items[0].uid = uid;
                const b = withAdd({ storeOpts: { override: { graphql: () => f } } });
                assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json,
                    { ok: false, error: 'This product cannot be added here' }, String(uid));
                assert.equal(addCall(b), undefined);
            }
        });

        test('unknown sku and GraphQL errors -> error, no post', async () => {
            const b = withAdd();
            assert.deepEqual((await b.run('add_to_cart', { sku: 'NOPE' })).json, { ok: false, error: 'Product not found or not available' });
            const c = withAdd({ wm: { t: ALL_TOOLS, sc: 'bad' } });
            assert.equal((await c.run('add_to_cart', { sku: '24-WB04' })).json.ok, false);
            assert.equal(addCall(c), undefined);
        });

        test('success is decided by the cart, not the response body', async () => {
            const refused = withAdd({ storeOpts: { addMode: 'noop' } });
            assert.deepEqual((await refused.run('add_to_cart', { sku: '24-WB04' })).json, {
                ok: false, message: 'The store did not add the product. See the product page',
                url: origin + '/push-it-messenger-bag.html', cart_count: 0
            });
            assert.equal(refused.beacons()[0].ok, 0);
            const redirect = withAdd({ storeOpts: { addMode: 'redirect' } });
            assert.equal((await redirect.run('add_to_cart', { sku: '24-WB04' })).json.ok, false);
            const full = withAdd({ storeOpts: { cart: fixture(site + '_cart_items.synthetic') } });
            assert.deepEqual((await full.run('add_to_cart', { sku: '24-WB04', qty: 3 })).json,
                { ok: true, message: 'Added to the cart', cart_count: 6 });
        });

        test('cart read failing before the post -> error; after the post -> one more read decides', async () => {
            const before = withAdd({ storeOpts: { fail: { section: 500 } } });
            assert.deepEqual((await before.run('add_to_cart', { sku: '24-WB04' })).json,
                { ok: false, error: 'The store answered with HTTP 500' });
            assert.equal(addCall(before), undefined, 'no post without a baseline count');
            const after = withAdd();
            let n = 0;
            const route = after.store.route;
            after.store.route = async (url, init, sb) => {
                if (url.includes('/customer/section/load/') && ++n === 2) {
                    throw new TypeError('Failed to fetch');
                }
                return route(url, init, sb);
            };
            assert.deepEqual((await after.run('add_to_cart', { sku: '24-WB04' })).json,
                { ok: true, message: 'Added to the cart', cart_count: 1 });
            assert.equal(n, 3, 'the cart was read once more');
            const lost = withAdd();
            const route2 = lost.store.route;
            let m = 0;
            lost.store.route = async (url, init, sb) => {
                if (url.includes('/customer/section/load/') && ++m >= 2) {
                    throw new TypeError('Failed to fetch');
                }
                return route2(url, init, sb);
            };
            assert.deepEqual((await lost.run('add_to_cart', { sku: '24-WB04' })).json,
                { ok: false, uncertain: true, message: 'The product may have been added - check get_cart' });
            assert.equal(lost.beacons()[0].ok, 0);
        });

        test('post failing at network level -> the cart is read again: not added', async () => {
            const b = withAdd({ storeOpts: { fail: { add: 'network' } } });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json, {
                ok: false, message: 'The store did not add the product. See the product page',
                url: origin + '/push-it-messenger-bag.html', cart_count: 0
            });
        });

        test('timeout during the post: aborted, the cart is read again, not reported as a plain timeout', async () => {
            const b = withAdd({ storeOpts: { hang: ['add'] } });
            const p = b.tools.get('add_to_cart').execute({ sku: '24-WB04' });
            for (let i = 0; i < 10 && !addCall(b); i++) {
                await flush();
            }
            assert.ok(addCall(b));
            b.fireTimers();
            assert.deepEqual(JSON.parse(await p), {
                ok: false, message: 'The store did not add the product. See the product page',
                url: origin + '/push-it-messenger-bag.html', cart_count: 0
            });
            assert.equal(addCall(b).init.signal.aborted, true);
        });

        test('result carries no ids, form key or personal data', async () => {
            const b = withAdd({ storeOpts: { cart: fixture(site + '_cart_items.synthetic') } });
            const { raw } = await b.run('add_to_cart', { sku: '24-WB04' });
            for (const bad of [FK, 'SENTINEL', 'example.test', 'cartId', '"14"', 'product=']) {
                assert.ok(!raw.includes(bad), bad);
            }
        });
    });

    describe(site + ': form key sources', () => {
        test('cookie form_key is used as is (among other cookies)', async () => {
            const b = withAdd({ cookie: 'mage-cache-sessid=true; form_key=' + FK + '; private_content_version=abc' });
            await b.run('add_to_cart', { sku: '24-WB04' });
            assert.equal(form(b).form_key, FK);
            assert.equal(b.cookieWrites.length, 0);
        });

        test('no cookie: window.hyva.getFormKey()', async () => {
            const b = withAdd({ cookie: '', hyva: { getFormKey: () => 'HyvaKey123456789' } });
            await b.run('add_to_cart', { sku: '24-WB04' });
            assert.equal(form(b).form_key, 'HyvaKey123456789');
            assert.equal(b.cookieWrites.length, 0);
        });

        test('invalid cookie value falls through to hyva; throwing hyva helper falls through to a generated key', async () => {
            const b = withAdd({ cookie: 'form_key=bad%20value', hyva: { getFormKey: () => { throw new Error('x'); } } });
            await b.run('add_to_cart', { sku: '24-WB04' });
            assert.match(form(b).form_key, /^[A-Za-z0-9]{16}$/);
        });

        test('nothing available: 16 random [A-Za-z0-9] chars set as a cookie like form-key-provider', async () => {
            const b = withAdd({ cookie: '' });
            await b.run('add_to_cart', { sku: '24-WB04' });
            const key = form(b).form_key;
            assert.match(key, /^[A-Za-z0-9]{16}$/);
            assert.deepEqual(b.cookieWrites, ['form_key=' + key + '; path=/; SameSite=Strict; Secure']);
            assert.ok(b.cookie.includes('form_key=' + key));
        });

        test('http origin: no Secure flag', async () => {
            const b = withAdd({ cookie: '', href: 'http://' + origin.slice(8) + '/gear.html' });
            await b.run('add_to_cart', { sku: '24-WB04' });
            assert.match(b.cookieWrites[0], /; SameSite=Strict$/);
        });

        test('no crypto and no other source -> error, no post', async () => {
            const b = withAdd({ cookie: '', noCrypto: true });
            assert.deepEqual((await b.run('add_to_cart', { sku: '24-WB04' })).json, { ok: false, error: 'No form key available' });
            assert.equal(addCall(b), undefined);
        });
    });

    describe(site + ': mini cart refresh, no navigation', () => {
        test('Hyva event dispatched only on success', async () => {
            const ok = withAdd();
            await ok.run('add_to_cart', { sku: '24-WB04' });
            assert.deepEqual(ok.events, ['reload-customer-section-data']);
            const no = withAdd({ storeOpts: { addMode: 'noop' } });
            await no.run('add_to_cart', { sku: '24-WB04' });
            assert.deepEqual(no.events, []);
        });

        test('Luma customer-data reload only when RequireJS already defines it', async () => {
            const reloads = [];
            const req = (name) => {
                assert.equal(name, 'Magento_Customer/js/customer-data');
                return { reload: (s, f) => reloads.push([plain(s), f]) };
            };
            req.defined = (name) => name === 'Magento_Customer/js/customer-data';
            const b = withAdd({ require: req });
            await b.run('add_to_cart', { sku: '24-WB04' });
            assert.deepEqual(reloads, [[['cart'], true]]);

            const notDefined = () => { throw new Error('must not require'); };
            notDefined.defined = () => false;
            const c = withAdd({ require: notDefined });
            assert.equal((await c.run('add_to_cart', { sku: '24-WB04' })).json.ok, true);
        });

        test('a throwing mini cart refresh does not turn success into failure', async () => {
            const req = () => { throw new Error('boom'); };
            req.defined = () => true;
            const b = withAdd({ require: req });
            assert.equal((await b.run('add_to_cart', { sku: '24-WB04' })).json.ok, true);
        });

        test('never navigates, never touches checkout or account endpoints', async () => {
            const b = withAdd();
            await b.run('add_to_cart', { sku: 'MH01', options: { color: 49, size: 168 } });
            await b.run('add_to_cart', { sku: '24-WB04' });
            for (const r of b.fetchCalls) {
                assert.doesNotMatch(r.url, /checkout\/(onepage|index|#)|\/checkout\/?$|payment|customer\/account|sales\/|rest\//, r.url);
            }
            assert.equal(b.sandbox.location.href, origin + '/gear/bags.html');
        });
    });
}
