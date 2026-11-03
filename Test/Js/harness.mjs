// Copyright © Panth Infotech. All rights reserved.
//
// Test harness for view/frontend/web/js/webmcp.js: runs the file in a node:vm context with a tiny fake browser
// (window, document with #panth-aiv-cfg, cookie, sessionStorage, location, fetch, timers, modelContext).
// Fixtures under ./fixtures were captured read-only from the dev store (hyva.test store "default",
// luma.test store "luma") on 2026-11-03; *.synthetic.json are hand-made in the same shape (cart with items).
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

export const SOURCE_PATH = fileURLToPath(new URL('../../view/frontend/web/js/webmcp.js', import.meta.url));
export const source = readFileSync(SOURCE_PATH, 'utf8');

export function fixture(name) {
    return JSON.parse(readFileSync(fileURLToPath(new URL('./fixtures/' + name + '.json', import.meta.url)), 'utf8'));
}

export const SITES = {
    hyva: { origin: 'https://hyva.test', store: 'default' },
    luma: { origin: 'https://luma.test', store: 'luma' }
};

/** copies a value out of the vm realm so deepStrictEqual compares structure only */
export const plain = (v) => (v === undefined ? v : JSON.parse(JSON.stringify(v)));

export const ALL_TOOLS = ['search_products', 'get_product', 'get_cart', 'add_to_cart'];

/**
 * Collector config as Block\Collector renders it (outer keys of 1.2 plus "wm")
 */
export function makeConfig(site = 'hyva', wm = {}) {
    const o = SITES[site].origin;
    return {
        u: o + '/panth_aiv/collect/index/',
        h: {}, s: {}, c: '', n: [], r: 0, q: 0,
        wm: Object.assign({
            u: o + '/static/version1/frontend/Panth/Infotech/en_US/Panth_AiVisibility/js/webmcp.js',
            t: ['search_products', 'get_product', 'get_cart'],
            n: 10,
            g: o + '/graphql',
            sc: SITES[site].store,
            b: o + '/',
            k: 1
        }, wm)
    };
}

function response(body, status = 200) {
    return {
        ok: status >= 200 && status < 300,
        status,
        type: 'basic',
        json: async () => {
            if (typeof body === 'string') {
                return JSON.parse(body);
            }
            return JSON.parse(JSON.stringify(body));
        }
    };
}

function abortError() {
    const e = new Error('The operation was aborted');
    e.name = 'AbortError';
    return e;
}

// catalogue of the fake store for cart/add: product id -> line data (configurable children by super_attribute)
const CATALOG = {
    14: { sku: '24-WB04', name: 'Push It Messenger Bag', price: 45, url: '/push-it-messenger-bag.html', type: 'simple' },
    62: { sku: 'MH01', name: 'Chaz Kangeroo Hoodie', price: 52, url: '/chaz-kangeroo-hoodie.html', type: 'configurable' }
};
const SIZES = { 166: 'XS', 167: 'S', 168: 'M', 169: 'L', 170: 'XL' };
const COLORS = { 49: 'Black', 52: 'Gray', 56: 'Orange' };

/**
 * What Magento's cart/add does to the cart section: raises the qty of the same line or adds a line, raises the
 * subtotal (kept as a "0.0000" string when the section had strings, like the live store) and recomputes
 * summary_count as the qty sum (checkout/cart_link/use_qty = 1, default) or the number of lines (store.useQty = 0)
 */
function addLine(store, form) {
    const c = store.cart.cart;
    const id = form.get('product');
    const qty = Number(form.get('qty'));
    const p = CATALOG[id] || { sku: 'P' + id, name: 'Product ' + id, price: 10, url: '/p' + id + '.html', type: 'simple' };
    const sku = p.type === 'configurable'
        ? p.sku + '-' + SIZES[form.get('super_attribute[146]')] + '-' + COLORS[form.get('super_attribute[93]')] : p.sku;
    c.items = Array.isArray(c.items) ? c.items : [];
    const line = c.items.find((i) => i.product_sku === sku);
    const strings = typeof c.subtotalAmount === 'string' || (line && typeof line.product_price_value === 'string');
    if (line) {
        line.qty = Number(line.qty) + qty;
    } else {
        const o = SITES[store.site].origin;
        c.items.unshift({
            product_type: p.type, options: [], qty, item_id: String(9000 + c.items.length), product_id: String(id),
            product_name: p.name, product_sku: sku, product_url: o + p.url, product_has_url: true,
            product_price: '<span class="price">$' + p.price.toFixed(2) + '</span>',
            product_price_value: strings ? p.price.toFixed(4) : p.price
        });
    }
    const subtotal = Number(c.subtotalAmount || 0) + p.price * qty;
    c.subtotalAmount = strings ? subtotal.toFixed(4) : subtotal;
    c.summary_count = store.useQty === 0 ? c.items.length : c.items.reduce((s, i) => s + Number(i.qty), 0);
}

/**
 * Fake store backend: GraphQL fixtures by variables, cart section state, cart/add mutating the state
 */
export function makeStore(site = 'hyva', opts = {}) {
    const store = {
        site,
        cart: JSON.parse(JSON.stringify(opts.cart || fixture(site + '_cart'))),
        // what cart/add does: 'add' (count + qty), 'noop' (Magento refused, count unchanged), 'redirect' (wrong form key)
        addMode: opts.addMode || 'add',
        // checkout/cart_link/use_qty: 1 = summary_count is the qty sum, 0 = the number of lines
        useQty: opts.useQty === 0 ? 0 : 1,
        hang: new Set(opts.hang || []),
        fail: Object.assign({}, opts.fail || {}),
        override: Object.assign({}, opts.override || {}),
        requests: []
    };
    store.route = async (url, init, sandbox) => {
        const o = SITES[site].origin;
        const kind = url === o + '/graphql' ? 'graphql'
            : url.startsWith(o + '/customer/section/load/') ? 'section'
                : url === o + '/checkout/cart/add' ? 'add'
                    : url === o + '/panth_aiv/collect/index/' ? 'beacon' : 'other';
        if (store.hang.has(kind)) {
            return new Promise((resolve, reject) => {
                if (init && init.signal) {
                    if (init.signal.aborted) {
                        reject(abortError());
                    }
                    init.signal.addEventListener('abort', () => reject(abortError()));
                }
            });
        }
        if (init && init.signal && init.signal.aborted) {
            throw abortError();
        }
        if (store.fail[kind] === 'network') {
            throw new TypeError('Failed to fetch');
        }
        if (typeof store.fail[kind] === 'number') {
            return response({ message: 'error page' }, store.fail[kind]);
        }
        if (kind === 'beacon') {
            return response({}, 204);
        }
        if (kind === 'graphql') {
            const req = JSON.parse(init.body);
            if (init.headers.Store !== SITES[site].store) {
                return response(fixture(site + '_badstore'));
            }
            if (store.override.graphql) {
                return response(store.override.graphql(req));
            }
            const v = req.variables || {};
            if ('q' in v) {
                if (v.q === 'bag') {
                    const f = fixture(site + '_search');
                    f.data.products.items = f.data.products.items.slice(0, v.n);
                    return response(f);
                }
                return response(fixture(site + '_search_empty'));
            }
            if (req.query.includes('filter:{sku:')) {
                const map = { '24-WB04': 'wb04', MH01: 'mh01', '24-WG080': 'wg080', '24-WG085_Group': 'wg085' };
                return response(map[v.v] ? fixture(site + '_sku_' + map[v.v]) : fixture(site + '_search_empty'));
            }
            if (req.query.includes('filter:{url_key:')) {
                return response(v.v === 'push-it-messenger-bag' ? fixture(site + '_urlkey') : fixture(site + '_search_empty'));
            }
            return response({ errors: [{ message: 'bad query' }] });
        }
        if (kind === 'section') {
            return response(store.override.section ? store.override.section() : store.cart);
        }
        if (kind === 'add') {
            if (store.addMode === 'redirect') {
                return { ok: false, status: 0, type: 'opaqueredirect', json: async () => { throw new SyntaxError('opaque'); } };
            }
            if (store.addMode === 'add') {
                addLine(store, new URLSearchParams(init.body));
                return response({});
            }
            return response({ backUrl: o + '/push-it-messenger-bag.html' });
        }
        return response({}, 404);
    };
    return store;
}

/**
 * Loads webmcp.js into a fresh fake browser.
 * mc: 'document' | 'navigator' | 'both' | 'provide' | 'none' | 'throwing'
 */
export function load(opts = {}) {
    const site = opts.site || 'hyva';
    const origin = SITES[site].origin;
    const config = opts.config === undefined ? makeConfig(site, opts.wm) : opts.config;
    const store = opts.store || makeStore(site, opts.storeOpts);
    const registered = [];
    const registerOptions = [];
    const provided = [];
    const fetchCalls = [];
    const events = [];
    const cookieWrites = [];
    const timers = new Map();
    let timerId = 0;
    let cookieJar = opts.cookie === undefined ? '' : opts.cookie;

    const modelContext = {
        registerTool(tool, options) {
            if (opts.mc === 'throwing' && tool.name === 'get_product') {
                throw new Error('duplicate tool');
            }
            registered.push(tool);
            registerOptions.push(options);
        }
    };
    const provideContext = {
        provideContext(ctx) {
            provided.push(ctx);
        }
    };

    const storage = new Map(Object.entries(opts.session || {}));
    const sessionStorage = opts.sessionThrows ? {
        getItem() { throw new Error('SecurityError'); },
        setItem() { throw new Error('SecurityError'); }
    } : {
        getItem: (k) => (storage.has(k) ? storage.get(k) : null),
        setItem: (k, v) => storage.set(k, String(v))
    };

    const location = new URL(opts.href || origin + '/gear/bags.html');
    const locationProxy = {
        href: location.href,
        origin: location.origin,
        protocol: location.protocol,
        hostname: location.hostname,
        pathname: location.pathname,
        assign() { throw new Error('navigation attempted'); },
        replace() { throw new Error('navigation attempted'); },
        reload() { throw new Error('navigation attempted'); }
    };

    const element = config === null ? null : {
        textContent: typeof config === 'string' ? config : JSON.stringify(config)
    };
    const document = {
        getElementById: (id) => (id === 'panth-aiv-cfg' ? element : null),
        get cookie() { return cookieJar; },
        set cookie(v) {
            cookieWrites.push(v);
            const pair = v.split(';')[0];
            const name = pair.split('=')[0];
            const kept = cookieJar.split('; ').filter((c) => c && c.split('=')[0] !== name);
            kept.push(pair);
            cookieJar = kept.join('; ');
        }
    };
    const navigator = {};
    if (opts.mc === 'document' || opts.mc === 'both' || opts.mc === 'throwing' || opts.mc === undefined) {
        document.modelContext = modelContext;
    }
    if (opts.mc === 'navigator' || opts.mc === 'both') {
        navigator.modelContext = opts.mc === 'both' ? { registerTool() { throw new Error('navigator used'); } } : modelContext;
    }
    if (opts.mc === 'provide') {
        document.modelContext = provideContext;
    }

    const sandbox = {
        document,
        navigator,
        location: locationProxy,
        sessionStorage,
        URL,
        URLSearchParams,
        AbortController: opts.noAbortController ? undefined : AbortController,
        atob,
        setTimeout: (fn, ms) => {
            timerId += 1;
            timers.set(timerId, { fn, ms });
            return timerId;
        },
        clearTimeout: (id) => timers.delete(id),
        CustomEvent: class CustomEvent {
            constructor(type) { this.type = type; }
        },
        dispatchEvent: (e) => { events.push(e.type); return true; },
        crypto: opts.noCrypto ? undefined : { getRandomValues: (a) => { for (let i = 0; i < a.length; i++) a[i] = (i * 37 + 11) % 256; return a; } },
        fetch: opts.noFetch ? undefined : (url, init) => {
            const copy = Object.assign({}, init || {});
            if (copy.headers) {
                copy.headers = plain(copy.headers);
            }
            fetchCalls.push({ url: String(url), init: copy });
            return store.route(String(url), init || {}, sandbox);
        }
    };
    if (opts.hyva) {
        sandbox.hyva = opts.hyva;
    }
    if (opts.require) {
        sandbox.require = opts.require;
    }
    if (opts.preloaded) {
        sandbox.panthAivWebmcp = 1;
    }
    sandbox.window = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(source, sandbox, { filename: 'webmcp.js' });

    const tools = new Map(registered.map((t) => [t.name, t]));
    for (const ctx of provided) {
        for (const t of ctx.tools) {
            tools.set(t.name, t);
        }
    }
    return {
        sandbox, store, config, tools, registered, registerOptions, provided, fetchCalls, events, timers, cookieWrites,
        storage,
        get cookie() { return cookieJar; },
        /** fetches other than beacons */
        requests: () => fetchCalls.filter((c) => !c.url.endsWith('/panth_aiv/collect/index/')),
        beacons: () => fetchCalls.filter((c) => c.url.endsWith('/panth_aiv/collect/index/')).map((c) => JSON.parse(c.init.body)),
        beaconCalls: () => fetchCalls.filter((c) => c.url.endsWith('/panth_aiv/collect/index/')),
        /** runs a tool and returns {raw, json} */
        async run(name, args, client) {
            const raw = await tools.get(name).execute(args, client);
            return { raw, json: JSON.parse(raw) };
        },
        fireTimers() {
            for (const [id, t] of [...timers]) {
                timers.delete(id);
                t.fn();
            }
        }
    };
}

/** lets queued promise callbacks run */
export function flush() {
    return new Promise((resolve) => setImmediate(resolve));
}
