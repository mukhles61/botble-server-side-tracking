'use strict';

/*
 * AddToCart before window.load: the REAL rendered gtm-script override and the REAL rendered storefront script on one page.
 *
 * Live finding (Hafsa Mart): the override sets window.botbleSstCartBridge while it is parsed, but registered its
 * ecommerce.cart.added listener inside boot(), which waits for window.load. A shopper who added to cart before load fired
 * (loadFired: false, bridge: true) hit the bridge -- the SST fallback stays silent -- and no listener: the AddToCart was lost.
 *
 * Run by tests/Feature/FrontendScriptBehaviourTest.php:  node tests/js/gtm-override-cart.test.js <dir>
 * <dir> holds gtm-script.js (inner <script> of the override) and manage-off.js (inner <script> of the storefront script).
 */

const vm = require('vm');
const fs = require('fs');
const path = require('path');

const dir = process.argv[2];
let passed = 0;
let failed = 0;

function t(name, condition, detail) {
    if (condition) { passed++; console.log('PASS ' + name); } else { failed++; console.log('FAIL ' + name + '  -> ' + JSON.stringify(detail)); }
}

/* a page still loading (readyState 'interactive', window.load not fired), jQuery present, the real Shofy event contract */
function page(order) {
    const docListeners = {};
    const winListeners = {};
    const pushes = [];
    const beacons = [];
    const timers = [];
    let clock = 1000000000000;

    const $ = () => ({
        on() { return this; }, data() { return undefined; }, closest() { return { length: 0 }; }, length: 0,
        scrollTop: () => 0, height: () => 1000, ajaxSend() {}, ajaxSuccess() {},
    });
    const sandbox = {
        console, JSON, Math, parseInt, parseFloat, Array, String, Number, Object, RegExp, URLSearchParams, Promise, Error,
        decodeURIComponent,
        Date: class extends Date { static now() { return clock; } },
        setTimeout: (fn) => { timers.push(fn); return timers.length; },
        clearTimeout() {},
        setInterval() { return 0; },
        Blob: class { constructor(parts) { this.text = parts.join(''); } },
        location: { href: 'https://shop.test/products/pump', search: '' },
        navigator: { sendBeacon: (url, blob) => { beacons.push(JSON.parse(blob.text)); return true; } },
        sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        $, jQuery: $,
    };
    sandbox.window = sandbox;
    sandbox.dataLayer = Object.assign([], { push(entry) { pushes.push(JSON.parse(JSON.stringify(entry))); } });
    sandbox.document = {
        readyState: 'interactive',
        visibilityState: 'visible',
        cookie: '_fbp=fb.1.1700000000000.1',
        addEventListener: (type, fn) => { (docListeners[type] = docListeners[type] || []).push(fn); },
        querySelectorAll: () => [],
    };
    sandbox.addEventListener = (type, fn) => { (winListeners[type] = winListeners[type] || []).push(fn); };

    vm.createContext(sandbox);
    order.forEach((file) => vm.runInContext(fs.readFileSync(path.join(dir, file), 'utf8'), sandbox));

    const flush = () => { while (timers.length) timers.shift()(); };

    return {
        sandbox, pushes, beacons,
        cartListeners: () => (docListeners['ecommerce.cart.added'] || []).length,
        /* Shofy: document.dispatchEvent(new CustomEvent('ecommerce.cart.added', { detail: { data: r, element: e, message: i, extraData: r.extra_data } })) */
        addToCart(extraData) {
            const r = { extra_data: extraData };
            const detail = { data: r, element: button, message: 'Added product to cart successfully!', extraData: r.extra_data };
            (docListeners['ecommerce.cart.added'] || []).forEach((fn) => fn({ detail }));
            flush();
        },
        load() {
            sandbox.document.readyState = 'complete';
            (winListeners.load || []).forEach((fn) => fn({}));
            flush();
        },
        advance(ms) { clock += ms; },
    };
}

const button = { jquery: false, getAttribute: (name) => (name === 'data-id' ? '1311' : null), closest: () => null };
/* the extraData captured on the live product page (plus the catalog id the add-to-cart response now carries) */
const liveItem = () => ({ item_id: 'HM-VEP-01', item_name: 'Electric Vacuum Pump for Vacuum Storage Bag - White', price: 550, quantity: 1, sst_catalog_id: '1311' });

for (const order of [['gtm-script.js', 'manage-off.js'], ['manage-off.js', 'gtm-script.js']]) {
    const label = order[0] === 'gtm-script.js' ? 'override first' : 'SST script first';
    const p = page(order);

    t(label + ': bridge is set while the page is still loading', p.sandbox.botbleSstCartBridge === true && p.sandbox.document.readyState !== 'complete');

    /* the live case: add to cart BEFORE window.load / before boot() */
    p.addToCart(liveItem());
    const early = p.pushes.filter((x) => x.event === 'add_to_cart');
    const earlyServer = p.beacons.filter((b) => b.event_name === 'AddToCart');
    t(label + ': an add before window.load is tracked: exactly one add_to_cart push and one server AddToCart', early.length === 1 && earlyServer.length === 1, { early, earlyServer });
    t(label + ': the push carries the SST event_id, the same id as the server copy', !!early[0] && /^sst_AddToCart_\d+_[a-z0-9]{1,8}$/.test(early[0].event_id) && earlyServer[0] && early[0].event_id === earlyServer[0].event_id, { push: early[0] && early[0].event_id, server: earlyServer[0] && earlyServer[0].event_id });
    t(label + ': content_ids / value / GA4 items are the live product\'s', !!early[0] && early[0].content_ids.join() === '1311' && early[0].meta_value === 550 && early[0].value === 550 && early[0].items[0].item_id === 'HM-VEP-01' && !('sst_catalog_id' in early[0].items[0]) && earlyServer[0].custom_data.content_ids.join() === '1311', early[0]);

    /* boot() runs later: it must not register a second add_to_cart listener or replay anything */
    const listenersBeforeLoad = p.cartListeners();
    p.load();
    t(label + ': window.load / boot() adds no add_to_cart listener and sends nothing by itself', p.cartListeners() === listenersBeforeLoad && p.pushes.filter((x) => x.event === 'add_to_cart').length === 1 && p.beacons.filter((b) => b.event_name === 'AddToCart').length === 1, { before: listenersBeforeLoad, after: p.cartListeners() });

    /* a later real add after load: still exactly one more (no doubled listener) */
    p.advance(2000);
    p.addToCart(liveItem());
    const all = p.pushes.filter((x) => x.event === 'add_to_cart');
    const allServer = p.beacons.filter((b) => b.event_name === 'AddToCart');
    t(label + ': a second add after load is exactly one more AddToCart with its own id', all.length === 2 && allServer.length === 2 && all[1].event_id === allServer[1].event_id && all[0].event_id !== all[1].event_id, { all: all.map((x) => x.event_id), server: allServer.map((b) => b.event_id) });

    /* the same add reported twice within 1s is still deduplicated (existing guard unchanged) */
    p.addToCart(liveItem());
    t(label + ': a repeat within 1s is still suppressed (existing 1s guard)', p.pushes.filter((x) => x.event === 'add_to_cart').length === 2 && p.beacons.filter((b) => b.event_name === 'AddToCart').length === 2);
}

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
