'use strict';

/*
 * Minimal browser stand-in for running the REAL rendered storefront script (resources/views/frontend/script.blade.php)
 * in Node: window/document/location, cookies, sessionStorage, sendBeacon, a jQuery-style ajax event bus,
 * a dataLayer, fbq, and fake timers. No third-party packages.
 */

const vm = require('vm');
const fs = require('fs');

function makeEnv(file, options = {}) {
    const storage = options.storage || new Map();
    const beacons = [];
    const fbqCalls = [];
    const pushes = [];
    const docListeners = {};
    const winListeners = {};
    const ajaxSend = [];
    const ajaxSuccess = [];
    const timers = [];
    let clock = options.now || 1000000000000;
    let timerSeq = 0;
    const cookies = Object.assign({}, options.cookies || {});

    const store = options.brokenStorage
        ? {
            getItem() { throw new Error('SecurityError'); },
            setItem() { throw new Error('QuotaExceeded'); },
            removeItem() { throw new Error('SecurityError'); },
        }
        : {
            getItem: (key) => (storage.has(key) ? storage.get(key) : null),
            setItem: (key, value) => storage.set(key, String(value)),
            removeItem: (key) => storage.delete(key),
        };

    const sandbox = {
        console, JSON, Math, parseInt, parseFloat, isNaN, Array, String, Number, Object, RegExp, URLSearchParams, Promise, Error,
        decodeURIComponent,
        Blob: class { constructor(parts) { this.text = parts.join(''); } },
        location: {
            href: options.href || 'https://shop.test/products/a',
            pathname: options.path || '/products/a',
            search: options.search || '',
        },
        navigator: {
            sendBeacon: (url, blob) => {
                if (options.beaconFails) return false;
                beacons.push(Object.assign({ url, at: clock }, JSON.parse(blob.text)));

                return true;
            },
        },
        fetch: (url, init) => {
            beacons.push(Object.assign({ url, at: clock, viaFetch: true }, JSON.parse(init.body)));

            return Promise.resolve();
        },
        /* options.minTimer emulates a background tab, where browsers clamp every timer to >= 1s */
        setTimeout: (fn, ms) => { const id = ++timerSeq; timers.push({ id, at: clock + Math.max(ms || 0, options.minTimer || 0), fn }); return id; },
        clearTimeout: (id) => { const i = timers.findIndex((t) => t.id === id); if (i >= 0) timers.splice(i, 1); },
        Date: class extends Date { static now() { return clock; } },
    };

    sandbox.dataLayer = options.noDataLayer
        ? undefined
        : Object.assign((options.dataLayerSeed || (options.gtm ? [{ 'gtm.start': clock, event: 'gtm.js' }] : [])).slice(), {
            push(entry) { pushes.push(JSON.parse(JSON.stringify(entry))); Array.prototype.push.call(this, entry); },
        });
    Object.defineProperty(sandbox, 'sessionStorage', { get() { return store; } });
    sandbox.window = sandbox;
    sandbox.document = {
        readyState: options.readyState || 'complete',
        visibilityState: options.hidden ? 'hidden' : 'visible',
        addEventListener: (type, fn) => { (docListeners[type] = docListeners[type] || []).push(fn); },
        querySelector: () => null,
        querySelectorAll: () => [],
    };
    Object.defineProperty(sandbox.document, 'cookie', {
        get() {
            if (options.cookieThrows) throw new Error('cookie blocked');

            return Object.entries(cookies).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('; ');
        },
    });
    sandbox.addEventListener = (type, fn) => { (winListeners[type] = winListeners[type] || []).push(fn); };
    if (options.fbq) sandbox.fbq = (...args) => fbqCalls.push(args);
    if (!options.noJquery) {
        sandbox.jQuery = () => ({ ajaxSend: (fn) => ajaxSend.push(fn), ajaxSuccess: (fn) => ajaxSuccess.push(fn) });
    }

    vm.createContext(sandbox);
    vm.runInContext(fs.readFileSync(file, 'utf8'), sandbox);

    const env = {
        sandbox, storage, beacons, fbqCalls, pushes, cookies,
        get now() { return clock; },
        /* advance fake time, running every timer that falls due on the way, in order */
        advance(ms) {
            const end = clock + ms;
            for (;;) {
                timers.sort((a, b) => a.at - b.at);
                if (!timers.length || timers[0].at > end) break;
                const next = timers.shift();
                clock = Math.max(clock, next.at);
                next.fn();
            }
            clock = end;
        },
        fireDocument: (type, event) => (docListeners[type] || []).forEach((fn) => fn(event)),
        fireWindow: (type, event) => (winListeners[type] || []).forEach((fn) => fn(event)),
        hide() { sandbox.document.visibilityState = 'hidden'; env.fireDocument('visibilitychange', {}); },
        /* one complete jQuery request; cartAdded dispatches ecommerce.cart.added while it is in flight */
        ajax(settings, response, o = {}) {
            const xhr = {};
            ajaxSend.forEach((fn) => fn({}, xhr, settings));
            if (o.cartAdded) env.fireDocument('ecommerce.cart.added', {});
            xhr.responseJSON = response;
            ajaxSuccess.forEach((fn) => fn({}, xhr, settings));
        },
        ajaxStart(settings) { const xhr = {}; ajaxSend.forEach((fn) => fn({}, xhr, settings)); return xhr; },
        ajaxEnd(xhr, settings, response) { xhr.responseJSON = response; ajaxSuccess.forEach((fn) => fn({}, xhr, settings)); },
        queue: () => { try { return JSON.parse(storage.get('botble_sst_pending_add_to_cart') || 'null'); } catch (e) { return 'INVALID'; } },
        track: (element, item) => sandbox.botbleSst.trackAddToCart(element, item),
    };

    return env;
}

/* a DOM-ish add-to-cart button: data-id on the button, or an id field on its form */
function button({ dataId, formId } = {}) {
    const form = formId === undefined ? null : { querySelector: (sel) => (sel === '[name="id"]' ? { value: formId } : null) };

    return {
        getAttribute: (name) => (name === 'data-id' && dataId !== undefined ? String(dataId) : null),
        closest: (sel) => (sel === 'form' ? form : null),
    };
}

module.exports = { makeEnv, button };
