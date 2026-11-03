/**
 * Copyright © Panth Infotech. All rights reserved.
 *
 * Panth AI Visibility - shop tools for browser AI agents (WebMCP, experimental).
 *
 * Loaded only by the collector snippet (Block\Collector, config key "wm") in browsers that expose
 * document.modelContext or navigator.modelContext. Reads its settings from the inert JSON element
 * #panth-aiv-cfg (key "wm"): u this file, t enabled tools, n max results, g GraphQL URL, sc store code,
 * b store base URL, k 1 = send "mcp" beacons to the collect URL (key "u" of the outer config).
 *
 * Tools: search_products, get_product (store GraphQL; prices follow the shopper's session, so customer-group prices
 * for a logged-in shopper, guest prices only when GraphQL sessions are disabled), get_cart (customer section "cart")
 * and add_to_cart (the normal storefront form endpoint, so the item lands in the shopper's own cart).
 * Every tool validates its input first, honours the agent's AbortSignal plus an 8 s timeout and resolves
 * to a compact JSON string; errors are {"ok":false,"error":"..."} and never throw into the agent.
 * Results carry catalogue data and product lines only: no customer, address or cart ids.
 * Nothing here navigates, checks out or touches the account. ES2017, no dependencies.
 */
(function () {
    'use strict';

    const w = window;
    const d = document;
    const RETRY = 'Open the product page to choose options';
    const MISSING = 'Product not found or not available';
    const ID = /^[1-9]\d{0,9}$/;
    const FORM_KEY = /^[A-Za-z0-9]{1,64}$/;
    // named entities decoded by text(), as code points
    const ENTITIES = {amp: 38, lt: 60, gt: 62, quot: 34, apos: 39, nbsp: 32, trade: 8482, reg: 174, copy: 169, ndash: 8211,
        mdash: 8212, hellip: 8230, euro: 8364, pound: 163, lsquo: 8216, rsquo: 8217, ldquo: 8220, rdquo: 8221};
    // a tag without a nested "<" (keeps the scan linear) or a stray angle bracket
    const TAG = /<[^<>]*>|[<>]/g;
    const FIELDS = '__typename uid sku name url_key url_suffix stock_status ' +
        'price_range{minimum_price{final_price{value currency}}} small_image{url label} short_description{html} ' +
        '... on ConfigurableProduct{configurable_options{attribute_uid attribute_code label values{value_index label}}}';
    let cfg;
    let wm;
    // product URL suffix as the store's GraphQL reports it (url_suffix); unknown until the first product answer
    let suffix;
    // add_to_cart calls run one after the other, so each one judges only its own cart change
    let queue = Promise.resolve();

    /**
     * Error whose message is safe to hand to the agent
     */
    function Fail(message) {
        this.message = message;
    }

    const has = (obj, key) => Object.prototype.hasOwnProperty.call(obj, key);
    const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
    const objects = (v) => (Array.isArray(v) ? v.filter(isObject) : []);
    // the cart section sends decimals as strings ("45.0000"): plain numeric strings count as numbers
    const num = (v) => ((typeof v === 'number' || /^-?\d+(\.\d+)?$/.test(v)) && isFinite(v) ? +v : null);
    const link = (v) => (typeof v === 'string' && /^https?:\/\/[^\s"<>]+$/i.test(v) ? v.slice(0, 500) : null);
    const fail = (error) => ({ok: false, error});

    /**
     * Plain text from merchant HTML: input pre-clipped (bounded regex work), tags removed, common entities decoded
     * and tags removed again (escaped markup stays harmless; unknown named entities stay as plain text), invisible,
     * bidi, filler, variation selector and Unicode tag characters turned into spaces, whitespace collapsed, clipped
     * without splitting a surrogate pair
     */
    function text(value, max) {
        const s = (typeof value === 'string' || typeof value === 'number' ? String(value) : '').slice(0, max * 20)
            .replace(/<(script|style)\b[\s\S]*?<\/\1\s*>/gi, ' ')
            .replace(TAG, ' ')
            .replace(/&(?:#(x?)([0-9a-f]{1,6})|([a-z]+));/gi, (all, hex, code, name) => {
                // unknown names stay as they are; a surrogate code (D800-DFFF) decodes to nothing
                code = name ? ENTITIES[name.toLowerCase()] : parseInt(code, hex ? 16 : 10);
                if (typeof code !== 'number') {
                    return all;
                }
                return code > 0xd7ff && code < 0xe000 ? '' : code > 31 && code < 0x110000 ? String.fromCodePoint(code) : ' ';
            })
            .replace(TAG, ' ')
            .replace(/(?:[\s\x00-\x1f\x7f-\x9f\xad\u034f\u061c\u115f\u180e\u200b-\u200f\u202a-\u202e\u2060-\u206f\u2800\u3164\ufe00-\ufe0f\ufff9-\ufffb]|\udb40[\udc00-\udc7f\udd00-\uddef]|\ud834[\udd73-\udd7a])+/g, ' ')
            .trim();
        return s.length > max ? s.slice(0, max).replace(/[\ud800-\udbff]$/, '').trim() : s;
    }

    /**
     * Entity id from a GraphQL uid (base64 of the numeric id for products and attributes), '' when not numeric
     */
    function decodeId(uid) {
        try {
            const id = w.atob(String(uid));
            return ID.test(id) ? id : '';
        } catch (e) {
            return '';
        }
    }

    /**
     * Minimal JSON Schema check for the shapes used here (object / string / integer): '' or the problem
     */
    function invalid(schema, value, path) {
        if (schema.type === 'object') {
            if (!isObject(value)) {
                return `${path} must be an object`;
            }
            for (const key of Object.keys(value)) {
                const rule = schema.properties && has(schema.properties, key) ? schema.properties[key] : schema.additionalProperties;
                const msg = rule ? invalid(rule, value[key], key) : `unknown argument ${text(key, 40)}`;
                if (msg) {
                    return msg;
                }
            }
            const missing = (schema.required || []).filter((r) => !has(value, r))[0];
            return missing ? `${missing} is required` : '';
        }
        if (schema.type === 'string') {
            return typeof value !== 'string' || value.length < schema.minLength || value.length > schema.maxLength ?
                `${path} must be text of ${schema.minLength}-${schema.maxLength} characters` :
                value.trim() ? '' : `${path} must not be blank`;
        }
        return Number.isInteger(value) && value >= schema.minimum && value <= schema.maximum ? '' :
            `${path} must be a whole number from ${schema.minimum} to ${schema.maximum}`;
    }

    /**
     * Same-origin fetch with the call's signal; non-2xx answers become an agent-safe error
     */
    async function request(url, init, signal) {
        const r = await w.fetch(url, Object.assign(init, {credentials: 'same-origin', signal}));
        if (!r.ok) {
            throw new Fail(`The store answered with HTTP ${r.status}`);
        }
        return r.json();
    }

    /**
     * Store GraphQL products query (input only as variables); "errors" means failure even on HTTP 200
     */
    async function products(params, args, variables, signal) {
        const j = await request(wm.g, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', Store: wm.sc},
            body: JSON.stringify({query: `query(${params}){products(${args}){items{${FIELDS}}}}`, variables})
        }, signal);
        if (!isObject(j) || j.errors || !isObject((j.data || {}).products)) {
            throw new Fail('The store could not run this query');
        }
        return objects(j.data.products.items);
    }

    async function one(filter, variables, signal) {
        const items = await products(`$v:String!`, `filter:{${filter}:{eq:$v}},pageSize:1`, variables, signal);
        if (!items.length) {
            throw new Fail(MISSING);
        }
        return items[0];
    }

    function productUrl(p) {
        const end = text(p.url_suffix, 20);
        if (typeof p.url_suffix === 'string') {
            suffix = end;
        }
        return typeof p.url_key === 'string' && p.url_key ? wm.b + encodeURIComponent(p.url_key) + end : null;
    }

    function summary(p) {
        const price = (p.price_range && p.price_range.minimum_price && p.price_range.minimum_price.final_price) || {};
        return {
            name: text(p.name, 200),
            sku: text(p.sku, 64),
            url: productUrl(p),
            price: num(price.value),
            currency: text(price.currency, 3) || null,
            in_stock: p.stock_status === 'IN_STOCK',
            image: link(p.small_image && p.small_image.url)
        };
    }

    /**
     * url_key from a product URL of the store (origin of wm.b): last path segment without the store's URL suffix. The loader config
     * has no suffix, so it is the url_suffix of an earlier GraphQL answer, else only ".html" / ".htm" is removed
     * (a url_key may contain dots: "item-2.0")
     */
    function urlKey(value) {
        try {
            const u = new URL(value, wm.b);
            const last = decodeURIComponent(u.pathname.split('/').filter(Boolean).pop() || '');
            const key = suffix === undefined ? last.replace(/\.html?$/i, '') :
                suffix && last.endsWith(suffix) ? last.slice(0, -suffix.length) : last;
            return u.origin === new URL(wm.b).origin ? key.slice(0, 255) : '';
        } catch (e) {
            return '';
        }
    }

    /**
     * Raw cart section of the shopper's own session (missing keys = empty)
     */
    async function section(signal) {
        const j = await request(`${wm.b}customer/section/load/?sections=cart&force_new_section_timestamp=true`, {
            method: 'GET',
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }, signal);
        return isObject(j) && isObject(j.cart) ? j.cart : {};
    }

    /**
     * Product lines and totals only. The line url is the product page (the parent of a configurable child, whose
     * own sku get_product cannot find); the section has no parent sku, so none is returned
     */
    function cart(c) {
        return {
            items: objects(c.items).slice(0, 100).map((i) => ({
                name: text(i.product_name, 200),
                sku: text(i.product_sku, 64),
                qty: num(i.qty),
                price: num(i.product_price_value),
                url: link(i.product_url)
            })),
            subtotal: num(c.subtotalAmount) || 0,
            count: num(c.summary_count) || 0,
            cart_url: `${wm.b}checkout/cart/`,
            checkout_url: `${wm.b}checkout/`
        };
    }

    /**
     * Form key like Magento's form-key-provider: cookie, else Hyva's helper, else a fresh random cookie
     */
    function formKey() {
        const m = /(?:^|;\s*)form_key=([^;]*)/.exec(d.cookie || '');
        let key = m ? m[1] : '';
        if (!FORM_KEY.test(key) && w.hyva && typeof w.hyva.getFormKey === 'function') {
            try {
                key = String(w.hyva.getFormKey() || '');
            } catch (e) {
                key = '';
            }
        }
        if (!FORM_KEY.test(key)) {
            if (!w.crypto || typeof w.crypto.getRandomValues !== 'function') {
                throw new Fail('No form key available');
            }
            key = Array.from(w.crypto.getRandomValues(new Uint8Array(16)), (b) => (b % 36).toString(36)).join('');
            d.cookie = `form_key=${key}; path=/; SameSite=Strict${w.location.protocol === 'https:' ? '; Secure' : ''}`;
        }
        return key;
    }

    /**
     * Ask the theme to redraw its mini cart (Hyva event; Luma customer-data only when RequireJS already has it)
     */
    function refreshMiniCart() {
        const module = 'Magento_Customer/js/customer-data';
        try {
            if (typeof w.require === 'function' && typeof w.require.defined === 'function' && w.require.defined(module)) {
                w.require(module).reload(['cart'], true);
            }
            // throws in a browser without CustomEvent: nothing left to do then
            w.dispatchEvent(new w.CustomEvent('reload-customer-section-data'));
        } catch (e) {
            // the cart itself is already updated
        }
    }

    /**
     * Simple / virtual / configurable products through POST checkout/cart/add; success = the cart count, the
     * subtotal or the quantity of this product's lines went up (the count alone misses a repeat add when the
     * store counts lines: checkout/cart_link/use_qty = 0). The 8 s budget restarts when the queued call begins; once
     * the POST is sent, a timeout or cancel ends in one more cart read, else an "uncertain" answer (beacon ok = 0)
     */
    async function addToCart(args, signal, ctx) {
        if (signal.aborted) {
            // timed out or cancelled while waiting in the queue (already answered): never touch the store
            return fail('Cancelled');
        }
        ctx.start();
        const p = await one('sku', {v: args.sku.trim()}, signal);
        const id = decodeId(p.uid);
        const url = productUrl(p);
        const conf = p.__typename === 'ConfigurableProduct';
        if (!id) {
            throw new Fail('This product cannot be added here');
        }
        if (p.stock_status !== 'IN_STOCK') {
            return {ok: false, message: MISSING, url};
        }
        const body = new URLSearchParams({product: id, qty: args.qty || 1});
        if (conf) {
            // every attribute must be chosen with one of its listed values
            const options = args.options || {};
            const picked = objects(p.configurable_options).map((o) => {
                const attr = decodeId(o.attribute_uid);
                const value = attr && has(options, o.attribute_code) ? options[o.attribute_code] : null;
                return value !== null && objects(o.values).some((v) => v.value_index === value) ?
                    [attr, value] : null;
            });
            if (!picked.length || picked.includes(null)) {
                return {ok: false, message: RETRY, url};
            }
            picked.forEach((pair) => body.append(`super_attribute[${pair[0]}]`, pair[1]));
        } else if (!/^(Simple|Virtual)Product$/.test(p.__typename)) {
            return {ok: false, message: RETRY, url};
        }
        // [count, subtotal, qty of this product's lines (parent id for configurable children, else the sku)]
        const state = async (sig) => {
            const c = await section(sig);
            const t = cart(c);
            return [t.count, t.subtotal, objects(c.items).reduce((sum, i) =>
                sum + (String(i.product_id) === id || i.product_sku === p.sku ? num(i.qty) || 0 : 0), 0)];
        };
        const before = await state(signal);
        body.append('form_key', formKey());
        // from here on a timeout or cancel no longer answers on its own: the POST may reach the store (a fetch
        // whose signal is already aborted is never sent)
        ctx.posted = 1;
        let after;
        try {
            await w.fetch(`${wm.b}checkout/cart/add`, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest'},
                body: body.toString(),
                credentials: 'same-origin',
                redirect: 'manual',
                signal
            });
            after = await state(signal);
        } catch (e) {
            // aborted, timed out or failed after the POST went out: read the cart once more, 4 s at most
            const own = new w.AbortController();
            const t = setTimeout(() => own.abort(), 4000);
            after = await state(own.signal).catch(() => 0);
            clearTimeout(t);
            if (!after) {
                return {ok: false, uncertain: true, message: 'The product may have been added - check get_cart'};
            }
        }
        // Magento's answer is no reliable success signal ({} / backUrl / redirect): compare the cart before and after
        if (after.some((v, k) => v > before[k])) {
            refreshMiniCart();
            return {ok: true, message: 'Added to the cart', cart_count: after[0]};
        }
        return {
            ok: false,
            message: `The store did not add the product. ${conf ? RETRY : 'See the product page'}`,
            url,
            cart_count: after[0]
        };
    }

    /**
     * One "mcp" beacon per call when tracking is on: tool name, ok and the first call of the session, nothing else
     */
    function beacon(tool, ok) {
        let n = 0;
        if (wm.k !== 1 || typeof cfg.u !== 'string') {
            return;
        }
        try {
            if (w.sessionStorage.getItem('panth_aiv_m') !== '1') {
                w.sessionStorage.setItem('panth_aiv_m', '1');
                n = 1;
            }
        } catch (e) {
            // n stays 0
        }
        try {
            w.fetch(cfg.u, {
                method: 'POST',
                body: JSON.stringify({t: 'mcp', tool, ok: ok ? 1 : 0, n}),
                keepalive: true,
                credentials: 'same-origin',
                headers: {'Content-Type': 'text/plain'}
            }).catch(() => {});
        } catch (e) {
            // counting must never disturb the agent
        }
    }

    /**
     * One tool call: validation, timeout + agent abort, error mapping, beacon, compact JSON string; always answers
     */
    function call(name, schema, run, args, client) {
        const ctrl = new w.AbortController();
        let agent;
        let timer;
        let onAbort;
        return new Promise((resolve) => {
            const finish = (result) => {
                resolve(result);
                clearTimeout(timer);
                try {
                    agent.removeEventListener('abort', onAbort);
                } catch (e) {
                    // no listener, or a signal without removeEventListener
                }
            };
            // a timeout or cancel answers at once, unless add_to_cart has already sent its POST (it answers itself)
            const stop = (message) => {
                ctrl.abort();
                if (!ctx.posted) {
                    finish(fail(message));
                }
            };
            // (re)starts the 8 s budget: at the call, and again when a queued add_to_cart begins
            const ctx = {
                start: () => {
                    clearTimeout(timer);
                    timer = setTimeout(() => stop('The store took too long to answer'), 8000);
                }
            };
            try {
                agent = client && client.signal;
                if (typeof args === 'string') {
                    try {
                        args = JSON.parse(args);
                    } catch (e) {
                        args = null;
                    }
                }
                if (args === undefined) {
                    args = {};
                }
                const msg = invalid(schema, args, 'input');
                if (msg) {
                    return finish(fail(`Invalid input: ${msg}`));
                }
                if (agent && agent.aborted) {
                    return finish(fail('Cancelled'));
                }
                if (agent && typeof agent.addEventListener === 'function') {
                    onAbort = () => stop('Cancelled');
                    agent.addEventListener('abort', onAbort);
                }
            } catch (e) {
                // hostile input (a throwing Proxy or getter): still one answer
                return finish(fail('Invalid input'));
            }
            ctx.start();
            Promise.resolve().then(() => run(args, ctrl.signal, ctx)).then(finish, (e) => {
                finish(fail(e instanceof Fail ? e.message : 'The store could not be reached'));
            });
        }).then((result) => {
            // add_to_cart is ok only when the item was added; a read tool fails only on a real error
            // (input, network, timeout, store), "not found" is a valid answer
            beacon(name, name === 'add_to_cart' ? result.ok === true : !(result.error && result.error !== MISSING));
            return JSON.stringify(result);
        });
    }

    /**
     * The four tools as WebMCP tool objects, in WebmcpTools::TOOLS order
     */
    function tools(max) {
        const str = (maxLength, description) => ({type: 'string', minLength: 1, maxLength, description});
        const int = (maximum, description) => ({type: 'integer', minimum: 1, maximum, description});
        const read = () => ({readOnlyHint: true, untrustedContentHint: true});
        const tool = (name, description, properties, required, annotations, run) => {
            const inputSchema = {type: 'object', properties, required, additionalProperties: false};
            return {name, description, inputSchema, annotations, execute: (args, client) => call(name, inputSchema, run, args, client)};
        };
        return [
            tool('search_products', 'Search the store catalogue. Returns [{name, sku, url, price, currency, in_stock, image}].',
                {query: str(100, 'Search words'), limit: int(max, 'Maximum results')}, ['query'], read(),
                async (args, signal) => {
                    const q = args.query.trim();
                    const items = await products('$q:String!,$n:Int!', 'search:$q,pageSize:$n', {q, n: args.limit || max}, signal);
                    return items.slice(0, max).map(summary);
                }),
            tool('get_product', 'One product by sku or by its product page URL on this store: details, short description ' +
                'and, for configurable products, the options add_to_cart needs.',
                {sku: str(64, 'Product SKU'), url: str(2048, 'Product page URL')}, [], read(),
                async (args, signal) => {
                    const key = args.url ? urlKey(args.url) : '';
                    let p;
                    if (args.sku) {
                        p = await one('sku', {v: args.sku.trim()}, signal);
                    } else if (key) {
                        p = await one('url_key', {v: key}, signal);
                    } else {
                        throw new Fail('Invalid input: give a sku or a product URL of this store');
                    }
                    const out = summary(p);
                    out.short_description = text(p.short_description && p.short_description.html, 600);
                    out.type = text(p.__typename, 40).replace(/Product$/, '').toLowerCase();
                    out.add_to_cart_supported = wm.t.includes('add_to_cart') && /^(simple|virtual|configurable)$/.test(out.type);
                    if (p.__typename === 'ConfigurableProduct') {
                        out.options = objects(p.configurable_options).slice(0, 20).map((o) => ({
                            attribute_code: text(o.attribute_code, 64),
                            label: text(o.label, 100),
                            values: objects(o.values).slice(0, 100).map((v) => ({label: text(v.label, 100), value_index: num(v.value_index)}))
                        }));
                    }
                    return out;
                }),
            tool('get_cart', 'The shopper\'s cart in this browser: lines [{name, sku, qty, price, url}], subtotal, count, ' +
                'cart and checkout URLs.', {}, [], read(), async (args, signal) => cart(await section(signal))),
            tool('add_to_cart', 'Add a simple, virtual or configurable product to the shopper\'s cart in this browser ' +
                '(options {attribute_code: value_index} from get_product). Never checks out.',
                {
                    sku: str(64, 'Product SKU'),
                    qty: int(100, 'Quantity, default 1'),
                    options: {type: 'object', additionalProperties: {type: 'integer', minimum: 0, maximum: 2147483647}}
                }, ['sku'], {consequentialHint: true},
                (args, signal, ctx) => {
                    const job = queue.then(() => addToCart(args, signal, ctx));
                    queue = job.catch(() => {});
                    return job;
                })
        ];
    }

    /**
     * A promise (or thenable) returned by the browser API must never end as an unhandled rejection
     */
    function quiet(result) {
        Promise.resolve(result).catch(() => {});
    }

    function init() {
        const mc = d.modelContext || (w.navigator && w.navigator.modelContext);
        const el = d.getElementById('panth-aiv-cfg');
        if (!mc || !el || w.panthAivWebmcp || typeof w.fetch !== 'function' || typeof w.AbortController !== 'function') {
            return;
        }
        cfg = JSON.parse(el.textContent);
        wm = isObject(cfg) && isObject(cfg.wm) ? cfg.wm : null;
        if (!wm || !Array.isArray(wm.t) || typeof wm.b !== 'string' || !wm.b) {
            return;
        }
        // get_cart works without GraphQL; the others need wm.g
        const list = tools(Math.min(25, Math.max(1, parseInt(wm.n, 10) || 10)))
            .filter((t) => wm.t.includes(t.name) && (t.name === 'get_cart' || (typeof wm.g === 'string' && wm.g !== '')));
        if (!list.length) {
            return;
        }
        w.panthAivWebmcp = 1;
        if (typeof mc.registerTool === 'function') {
            const page = new w.AbortController();
            list.forEach((t) => {
                try {
                    quiet(mc.registerTool(t, {signal: page.signal}));
                } catch (e) {
                    // a tool with this name may already exist: keep the others
                }
            });
        } else if (typeof mc.provideContext === 'function') {
            quiet(mc.provideContext({tools: list}));
        }
    }

    try {
        init();
    } catch (e) {
        // never break the page
    }
}());
