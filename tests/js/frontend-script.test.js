'use strict';

/*
 * Behaviour tests for the rendered storefront script. Run by tests/Feature/FrontendScriptBehaviourTest.php, which renders
 * the real Blade view to <dir>/manage-off.js (production setup: GTM owns the browser Meta events) and <dir>/manage-on.js
 * (the plugin fires fbq itself), then calls:  node tests/js/frontend-script.test.js <dir>
 */

const fs = require('fs');
const path = require('path');
const { makeEnv, button } = require('./harness');

const dir = process.argv[2];
const OFF = path.join(dir, 'manage-off.js');
const ON = path.join(dir, 'manage-on.js');
const KEY = 'botble_sst_pending_add_to_cart';
const T0 = 1000000000000;
let passed = 0;
let failed = 0;

function t(name, condition, detail) {
    if (condition) { passed++; console.log('PASS ' + name); } else { failed++; console.log('FAIL ' + name + '  -> ' + JSON.stringify(detail)); }
}

/* the view renders `var pageEvents = [...];` -- swap in the descriptors a given page would receive from PHP */
function load(file, pageEvents, options = {}) {
    const source = fs.readFileSync(file, 'utf8').replace(/var pageEvents = .*?;\n/, 'var pageEvents = ' + JSON.stringify(pageEvents || []) + ';\n');
    const temp = path.join(dir, 'variant-' + process.pid + '-' + Math.random().toString(36).slice(2) + '.js');
    fs.writeFileSync(temp, source);

    try { return makeEnv(temp, options); } finally { fs.unlinkSync(temp); }
}

const ofType = (env, name) => env.beacons.filter((b) => b.event_name === name);
const dl = (env, name) => env.pushes.filter((p) => p.event === name);
const item = (sku, quantity, price) => ({ item_id: sku, quantity, price });
const request = (id, quantity) => ({ url: 'https://shop.test/cart/add-to-cart', data: 'id=' + id + '&qty=' + quantity + '&checkout=1&_token=x' });
const buyNow = (sku, quantity, price) => ({ error: false, data: { next_url: 'https://shop.test/checkout/tok', extra_data: item(sku, quantity, price) } });
const descriptor = (name, id, customData, serverCopy = true) => ({ event_name: name, event_id: id, custom_data: customData, server_copy: serverCopy });
const consume = (storage, options = {}) => load(OFF, [], Object.assign({ storage, href: 'https://shop.test/checkout/tok', path: '/checkout/tok', cookies: { _fbp: 'fb.1.1700000000000.1' } }, options));
const READY = { cookies: { _fbp: 'fb.1.1700000000000.111', _fbc: 'fb.1.1700000000000.AbC' } };

/* ------------------------------------------------------------------ PageView */
{
    const e = load(OFF, [], READY);
    const views = ofType(e, 'PageView');
    const pushes = dl(e, 'page_view');
    t('PV1 exactly one server PageView and one page_view dataLayer event', views.length === 1 && pushes.length === 1, { views: views.length, pushes: pushes.length });
    t('PV2 PageView browser event_id === server event_id (exact string)', views[0].event_id === pushes[0].event_id && /^sst_PageView_\d+_[a-z0-9]{1,8}$/.test(views[0].event_id), { server: views[0].event_id, browser: pushes[0].event_id });
    t('PV3 GTM owns the browser event: the script itself calls fbq zero times', load(OFF, [], Object.assign({ fbq: true }, READY)).fbqCalls.length === 0);
    const on = load(ON, [], Object.assign({ fbq: true }, READY));
    t('PV4 manageMeta on: exactly one fbq PageView whose eventID equals the server id', on.fbqCalls.length === 1 && on.fbqCalls[0][1] === 'PageView' && on.fbqCalls[0][3].eventID === ofType(on, 'PageView')[0].event_id, on.fbqCalls);
    const second = load(OFF, [], Object.assign({ now: T0 + 5 }, READY));
    t('PV5 two page loads never share an id', ofType(second, 'PageView')[0].event_id !== views[0].event_id);
    let ok = true; let bare;
    try { bare = load(OFF, [], Object.assign({ noDataLayer: true, noJquery: true }, READY)); } catch (error) { ok = false; }
    t('PV6 no jQuery and no dataLayer yet: no error, dataLayer created with the page_view', ok && Array.isArray(bare.sandbox.dataLayer) && bare.sandbox.dataLayer.some((p) => p.event === 'page_view'));

    const metaKeys = ['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'];
    const index = e.pushes.findIndex((p) => p.event === 'page_view');
    const release = e.pushes[index + 1];
    t('PV7 the push right after page_view is a release: no `event` key (so it triggers nothing) and every Meta key blanked, so the PageView id cannot be read by a later push', !!release && release.event === undefined && metaKeys.every((key) => release[key] === '') && Object.keys(release).length === metaKeys.length, release);
    t('PV8 exactly one release per page load, and it comes after the page_view push, never before it', e.pushes.filter((p) => p.event === undefined).length === 1 && index === 0 && e.pushes.length === 2, e.pushes);
}

/* --------------------------------------------------------------- ViewContent */
{
    const product = { content_ids: ['16'], content_name: 'Bag', content_type: 'product', contents: [{ id: '16', quantity: 1, item_price: 340 }], currency: 'BDT', value: 340 };
    const e = load(OFF, [descriptor('ViewContent', 'sst_ViewContent_1_aaa', product)], READY);
    const vc = ofType(e, 'ViewContent');
    t('VC1 product page: exactly one server ViewContent carrying the PHP-minted id and full payload', vc.length === 1 && vc[0].event_id === 'sst_ViewContent_1_aaa' && vc[0].custom_data.content_ids[0] === '16' && vc[0].custom_data.value === 340 && vc[0].custom_data.content_name === 'Bag', vc);
    t('VC2 the script never mints a ViewContent id of its own', ofType(load(OFF, [], READY), 'ViewContent').length === 0);
    t('VC3 home / listing / category / search / cart (no descriptor): zero ViewContent, one PageView', (() => { const h = load(OFF, [], { href: 'https://shop.test/', path: '/', cookies: READY.cookies }); return ofType(h, 'ViewContent').length === 0 && ofType(h, 'PageView').length === 1; })());
    const on = load(ON, [descriptor('ViewContent', 'sst_ViewContent_1_aaa', product)], Object.assign({ fbq: true }, READY));
    const fb = on.fbqCalls.filter((c) => c[1] === 'ViewContent');
    t('VC4 manageMeta on: one fbq ViewContent, eventID === server event_id', fb.length === 1 && fb[0][3].eventID === ofType(on, 'ViewContent')[0].event_id);
}

/* ------------------------------------------------------------ InitiateCheckout */
{
    const cart = { content_ids: ['5', '7'], content_type: 'product', contents: [{ id: '5', quantity: 2, item_price: 100 }, { id: '7', quantity: 1, item_price: 50 }], currency: 'BDT', num_items: 3, value: 250 };
    const e = load(OFF, [descriptor('InitiateCheckout', 'sst_InitiateCheckout_1_bbb', cart)], Object.assign({ path: '/checkout/tok', href: 'https://shop.test/checkout/tok' }, READY));
    const ic = ofType(e, 'InitiateCheckout');
    t('IC1 checkout: exactly one server InitiateCheckout with the PHP id, items and value', ic.length === 1 && ic[0].event_id === 'sst_InitiateCheckout_1_bbb' && ic[0].custom_data.content_ids.join() === '5,7' && ic[0].custom_data.value === 250 && ic[0].source_url === 'https://shop.test/checkout/tok', ic);
    t('IC2 no descriptor (repeat visit suppressed by PHP, or the thank-you page): zero InitiateCheckout', ofType(load(OFF, [], Object.assign({ path: '/checkout/tok/success', href: 'https://shop.test/checkout/tok/success' }, READY)), 'InitiateCheckout').length === 0);
    t('IC3 the path no longer matters: a URL containing "checkout" without a descriptor sends nothing', ofType(load(OFF, [], Object.assign({ path: '/checkout/anything', href: 'https://shop.test/checkout/anything' }, READY)), 'InitiateCheckout').length === 0);
}

/* ------------------------------------------------------------------- Purchase */
{
    const purchase = { currency: 'BDT', value: 690, order_id: '#100015', content_type: 'product', content_ids: ['5'], contents: [{ id: '5', quantity: 2, item_price: 300 }] };
    const off = load(OFF, [descriptor('Purchase', '#100015', purchase, false)], READY);
    t('PU1 Purchase is never posted to the browser endpoint (server copy is sent by the order observers)', ofType(off, 'Purchase').length === 0);
    const on = load(ON, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ fbq: true }, READY));
    const fb = on.fbqCalls.filter((c) => c[1] === 'Purchase');
    t('PU2 manageMeta on: one fbq Purchase with eventID === the order code, value and contents as the server', fb.length === 1 && fb[0][3].eventID === '#100015' && fb[0][2].value === 690 && fb[0][2].order_id === '#100015', fb);
    t('PU3 no descriptor (reload of the thank-you page): no Purchase anywhere', load(ON, [], Object.assign({ fbq: true }, READY)).fbqCalls.filter((c) => c[1] === 'Purchase').length === 0);

    /* the plugin's own `purchase` push: the only id-bearing one (core's push carries blank Meta keys), once per order per tab */
    const metaKeys = ['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'];
    const owned = load(OFF, [descriptor('Purchase', '#100015', purchase, false)], READY);
    const ownedPush = dl(owned, 'purchase');
    const at = owned.pushes.findIndex((p) => p.event === 'purchase');
    t('PU4 no core push (push_datalayer): the script pushes ONE purchase with the order code as event_id, and the value / contents / order id the Meta tag reads', ownedPush.length === 1 && ownedPush[0].event_id === '#100015' && ownedPush[0].order_id === '#100015' && ownedPush[0].transaction_id === '#100015' && ownedPush[0].meta_value === 690 && ownedPush[0].currency === 'BDT' && JSON.stringify(ownedPush[0].contents) === JSON.stringify(purchase.contents) && JSON.stringify(ownedPush[0].content_ids) === JSON.stringify(['5']), ownedPush);
    const releaseAfter = owned.pushes[at + 1];
    t('PU5 the purchase push is followed at once by a release (no event key, every Meta key blank), so its id can be read by that push only', !!releaseAfter && releaseAfter.event === undefined && metaKeys.every((key) => releaseAfter[key] === ''), releaseAfter);
    const tab = new Map();
    const first = load(OFF, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ storage: tab }, READY));
    const replay = load(OFF, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ storage: tab }, READY));
    t('PU6 a history restore re-runs the cached page (same tab, descriptor still inlined): the first run pushes ONE id-bearing purchase, the replay pushes none', dl(first, 'purchase').length === 1 && dl(replay, 'purchase').length === 0 && dl(replay, 'purchase').every((p) => !p.event_id), { first: dl(first, 'purchase').length, replay: dl(replay, 'purchase').length });
    const replays = [1, 2, 3].map(() => load(OFF, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ storage: tab }, READY)));
    t('PU6b reload, back, forward and a repeated visit in the same tab: still zero, and the replayed page still sends its own PageView', replays.every((r) => dl(r, 'purchase').length === 0 && dl(r, 'page_view').length === 1));
    const otherOrder = load(OFF, [descriptor('Purchase', '#100016', purchase, false)], Object.assign({ storage: tab }, READY));
    t('PU6c the guard is per order: another order in the same tab still gets its one Purchase', dl(otherOrder, 'purchase').length === 1 && dl(otherOrder, 'purchase')[0].event_id === '#100016');
    const blocked = load(OFF, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ storage: { has() { throw new Error('denied'); }, get() { throw new Error('denied'); }, set() { throw new Error('denied'); }, delete() {} } }, READY));
    t('PU6d storage unavailable (private mode): the guard fails open, the first Purchase is still emitted', dl(blocked, 'purchase').length === 1);
    const tabOn = new Map();
    const firstOn = load(ON, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ fbq: true, storage: tabOn }, READY));
    const replayOn = load(ON, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ fbq: true, storage: tabOn }, READY));
    t('PU6e manageMeta on: the fbq Purchase is emitted once, and a replay in the same tab calls fbq for no Purchase', firstOn.fbqCalls.filter((c) => c[1] === 'Purchase').length === 1 && replayOn.fbqCalls.filter((c) => c[1] === 'Purchase').length === 0);
    const managed = load(ON, [descriptor('Purchase', '#100015', purchase, false)], Object.assign({ fbq: true }, READY));
    t('PU7 manageMeta on: the plugin fires fbq itself, once, and pushes no dataLayer purchase (no GTM tag to double it)', managed.fbqCalls.filter((c) => c[1] === 'Purchase').length === 1 && dl(managed, 'purchase').length === 0, managed.fbqCalls);
    t('PU8 no descriptor (payment pending, denied, already claimed): no purchase push at all, and only the page_view id is ever on the page', dl(load(OFF, [], READY), 'purchase').length === 0 && dl(load(OFF, [], READY), 'page_view').length === 1);
    t('PU9 the purchase push never reaches the browser endpoint (the server copy comes from the order observers)', ofType(owned, 'Purchase').length === 0);
}

/* ------------------------------------------------------------------ AddToCart */
{
    const e = load(OFF, [], READY);
    const before = e.beacons.length;
    const fields = e.track(button({ formId: 16 }), item('HM-1', 1, 340));
    const atc = ofType(e, 'AddToCart');
    t('A1 qty 1: one server AddToCart; dataLayer fields carry the same id, content_ids, contents, value', e.beacons.length === before + 1 && atc.length === 1 && fields.event_id === atc[0].event_id && fields.content_ids.join() === '16' && fields.contents[0].quantity === 1 && fields.meta_value === 340 && fields.content_type === 'product', { fields, atc });
    t('A1b server custom_data matches the dataLayer fields', atc[0].custom_data.value === 340 && atc[0].custom_data.currency === 'USD' && atc[0].custom_data.contents[0].id === '16');

    const three = e.track(button({ dataId: 16 }), item('HM-1', 3, 340));
    const last = ofType(e, 'AddToCart')[1];
    t('A2 qty 3: value 1020, contents quantity 3, ids equal', three.meta_value === 1020 && three.contents[0].quantity === 3 && last.custom_data.value === 1020 && last.custom_data.contents[0].quantity === 3 && three.event_id === last.event_id, { three, last });

    const a = e.track(button({ dataId: 5 }), item('A', 2, 100));
    const b = e.track(button({ dataId: 7 }), item('B', 1, 50));
    const beaconsAB = ofType(e, 'AddToCart').slice(-2);
    t('A3 two rapid legitimate adds of different products: two distinct ids, each beacon paired with its own product/value', a.event_id !== b.event_id && beaconsAB[0].event_id === a.event_id && beaconsAB[0].custom_data.content_ids[0] === '5' && beaconsAB[0].custom_data.value === 200 && beaconsAB[1].event_id === b.event_id && beaconsAB[1].custom_data.content_ids[0] === '7' && beaconsAB[1].custom_data.value === 50, { a, b, beaconsAB });

    const x = e.track(button({ dataId: 9 }), item('C', 1, 10));
    const y = e.track(button({ dataId: 9 }), item('C', 1, 10));
    t('A4 two rapid identical adds (same product, same tick): two distinct ids and two server events (no shared slot, no 1.5s drop)', x.event_id !== y.event_id && ofType(e, 'AddToCart').filter((c) => c.custom_data.content_ids[0] === '9').length === 2);

    const none = e.track(button({}), item('D', 1, 10));
    t('A5 no product id resolvable: still one event with empty content_ids (no exception)', none && none.content_ids.length === 0);
    t('A6 a failed add never calls the tracker and queues nothing: zero events', (() => { const f = load(OFF, [], READY); f.ajax(request(5, 1), { error: true, message: 'Out of stock' }); return ofType(f, 'AddToCart').length === 0 && f.queue() === null; })());

    const on = load(ON, [], Object.assign({ fbq: true }, READY));
    const f = on.track(button({ dataId: 16 }), item('HM-1', 1, 340));
    const fb = on.fbqCalls.filter((c) => c[1] === 'AddToCart');
    t('A7 manageMeta on: exactly one fbq AddToCart, eventID === server event_id === dataLayer event_id', fb.length === 1 && fb[0][3].eventID === f.event_id && ofType(on, 'AddToCart')[0].event_id === f.event_id);
    t('A8 the plugin no longer keeps a shared single-slot id store', !('botbleSstEventIds' in e.sandbox));
    const released = load(OFF, [], READY);
    const pushedBefore = released.pushes.length;
    released.track(button({ formId: 16 }), item('SKU', 1, 340));
    t('A9 a normal add pushes nothing itself (the override does), then schedules exactly one release for after that push', released.pushes.length === pushedBefore);
    released.advance(0);
    const pushedAfter = released.pushes.slice(pushedBefore);
    t('A10 the release blanks every Meta key and has no `event` key, so the AddToCart id cannot be read by a later push', pushedAfter.length === 1 && pushedAfter[0].event === undefined && ['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'].every((key) => pushedAfter[0][key] === ""), pushedAfter);
    const failedAdd = load(OFF, [], READY);
    const failedBefore = failedAdd.pushes.length;
    failedAdd.advance(5);
    t('A11 no add, no release: a page with no confirmed add never gains an extra push', failedAdd.pushes.length === failedBefore);
}

/* --------------------------------------------------------------- Buy Now queue */
{
    const e = load(OFF, [], { href: 'https://shop.test/products/a', cookies: READY.cookies });
    e.ajax(request(5, 1), buyNow('SKU-A', 1, 650));
    const q = e.queue();
    t('B1 a successful Buy Now queues exactly one entry bound to its own product', q && q.length === 1 && q[0].contentId === '5' && q[0].sourceUrl === 'https://shop.test/products/a', q);
    const c = consume(e.storage);
    const push = dl(c, 'add_to_cart');
    const beacons = ofType(c, 'AddToCart');
    t('B2 next page: one add_to_cart push + one server AddToCart with the SAME event_id, correct value/qty/source', push.length === 1 && beacons.length === 1 && push[0].event_id === beacons[0].event_id && push[0].value === 650 && beacons[0].custom_data.value === 650 && beacons[0].source_url === 'https://shop.test/products/a' && push[0].content_ids[0] === '5' && push[0].meta_value === 650, { push, beacons });
    t('B3 the queue key is consumed; a reload / back / forward replays nothing', c.queue() === null && ofType(consume(e.storage), 'AddToCart').length === 0 && dl(consume(e.storage), 'add_to_cart').length === 0);
    const order = c.pushes.map((p) => (p.event === undefined ? 'release' : p.event));
    t('B3b Buy Now: add_to_cart, its release, then page_view and its release -- the AddToCart id is blanked before anything else on the page can read it', order.join() === 'add_to_cart,release,page_view,release', order);
    t('B4 order: the remembered AddToCart is sent before this page\'s own boot events', c.beacons[0].event_name === 'AddToCart' && c.beacons.findIndex((b) => b.event_name === 'PageView') > 0, c.beacons.map((b) => b.event_name));

    const three = load(OFF, [], { href: 'https://shop.test/products/a', cookies: READY.cookies });
    three.ajax(request(5, 3), buyNow('SKU-A', 3, 650));
    const c3 = consume(three.storage);
    t('B5 Buy Now qty 3: value 1950, quantity 3, ids equal', dl(c3, 'add_to_cart')[0].value === 1950 && dl(c3, 'add_to_cart')[0].contents[0].quantity === 3 && ofType(c3, 'AddToCart')[0].custom_data.contents[0].quantity === 3 && dl(c3, 'add_to_cart')[0].event_id === ofType(c3, 'AddToCart')[0].event_id);

    const ab = load(OFF, [], { cookies: READY.cookies });
    const sA = request(5, 2); const sB = request(7, 3);
    const xa = ab.ajaxStart(sA); const xb = ab.ajaxStart(sB);
    ab.ajaxEnd(xb, sB, buyNow('B', 3, 50)); ab.ajaxEnd(xa, sA, buyNow('A', 2, 100));
    const cab = consume(ab.storage); const p = dl(cab, 'add_to_cart');
    t('B6 out-of-order Buy Now responses: product A never gets product B\'s quantity/value', p.length === 2 && p[0].content_ids[0] === '7' && p[0].value === 150 && p[1].content_ids[0] === '5' && p[1].value === 200 && p[0].event_id !== p[1].event_id, p);

    const dup = load(OFF, [], { cookies: READY.cookies });
    dup.ajax(request(5, 1), buyNow('A', 1, 100)); dup.ajax(request(5, 1), buyNow('A', 1, 100));
    const cd = consume(dup.storage);
    t('B7 two identical successful Buy Now requests: two events, two distinct ids, two server copies', dl(cd, 'add_to_cart').length === 2 && dl(cd, 'add_to_cart').every((x) => x.event_id) && ofType(cd, 'AddToCart').length === 2 && new Set(ofType(cd, 'AddToCart').map((b) => b.event_id)).size === 2);

    for (const [label, response] of [['failed', { error: true, data: { next_url: 'u', extra_data: { quantity: 1 } } }], ['no next_url', { error: false, data: { extra_data: { quantity: 1 } } }], ['no extra_data', { error: false, data: { next_url: 'u' } }], ['string data', { error: false, data: 'x' }], ['undefined', undefined], ['extra_data string', { error: false, data: { next_url: 'u', extra_data: 'x' } }], ['extra_data array', { error: false, data: { next_url: 'u', extra_data: [1] } }], ['extra_data {}', { error: false, data: { next_url: 'u', extra_data: {} } }]]) {
        const m = load(OFF, [], { cookies: READY.cookies }); m.ajax(request(5, 1), response);
        t('B8 ' + label + ' response queues nothing', m.queue() === null, m.queue());
    }
    const normal = load(OFF, [], { cookies: READY.cookies }); normal.ajax(request(5, 1), buyNow('X', 1, 1), { cartAdded: true });
    t('B9 a request the theme already reported via ecommerce.cart.added is never queued (no double)', normal.queue() === null);

    const old = load(OFF, [], { cookies: READY.cookies }); old.ajax(request(5, 1), buyNow('A', 1, 100)); old.advance(600001);
    t('B10 an entry older than 10 minutes never fires', ofType(consume(old.storage, { now: old.now }), 'AddToCart').length === 0);
    const edge = load(OFF, [], { cookies: READY.cookies }); edge.ajax(request(5, 1), buyNow('A', 1, 100)); edge.advance(600000);
    t('B11 an entry exactly 10 minutes old fires once', ofType(consume(edge.storage, { now: edge.now }), 'AddToCart').length === 1);
    const st = new Map([[KEY, JSON.stringify([{ at: 'x', item: { quantity: 1 } }, null, 5, 'str', { item: { quantity: 1 } }, { at: T0, item: 'x' }, { at: T0, item: [1] }, { at: T0, item: {} }])]]);
    let ok = true; let cs; try { cs = consume(st); } catch (error) { ok = false; }
    t('B12 malformed stored entries are ignored without error and the key is cleared', ok && ofType(cs, 'AddToCart').length === 0 && cs.queue() === null);
    let broke = true; let bs; try { bs = load(OFF, [], { brokenStorage: true, cookies: READY.cookies }); bs.ajax(request(5, 1), buyNow('A', 1, 100)); } catch (error) { broke = false; }
    t('B13 sessionStorage unavailable: the script still boots (PageView sent), nothing throws', broke && ofType(bs, 'PageView').length === 1);
    let noCookieApi = true; let nc; try { nc = load(OFF, [], { cookieThrows: true }); } catch (error) { noCookieApi = false; }
    t('B14 document.cookie throwing (blocked cookies): no exception, events still sent', noCookieApi && ofType(nc, 'PageView').length === 1);
}

/* ------------------------------------------------------- _fbp / _fbc and timing */
{
    const returning = load(OFF, [], { cookies: { _fbp: 'fb.1.1700000000000.111', _fbc: 'fb.1.1700000000000.AbC' }, gtm: true });
    const pv = ofType(returning, 'PageView')[0];
    t('C1 returning visitor: _fbp and _fbc are read at once and posted with the event (no delay)', pv && pv.fbp === 'fb.1.1700000000000.111' && pv.fbc === 'fb.1.1700000000000.AbC' && pv.at === T0, pv);
    returning.track(button({ dataId: 1 }), item('S', 1, 1));
    t('C2 the same _fbp is preserved on the later AddToCart', ofType(returning, 'AddToCart')[0].fbp === 'fb.1.1700000000000.111');

    const fresh = load(OFF, [descriptor('ViewContent', 'sst_ViewContent_1_x', { content_ids: ['1'] })], { gtm: true });
    t('C3 new visitor with GTM on the page: the server copies wait (nothing sent at t=0)', fresh.beacons.length === 0, fresh.beacons.length);
    fresh.cookies._fbp = 'fb.1.1700000000123.999';
    fresh.advance(100);
    t('C4 as soon as Meta creates _fbp the queued PageView + ViewContent go out together, in order, with fbp (within 100ms of it appearing)', fresh.beacons.length === 2 && fresh.beacons[0].event_name === 'PageView' && fresh.beacons[1].event_name === 'ViewContent' && fresh.beacons.every((b) => b.fbp === 'fb.1.1700000000123.999'), fresh.beacons);

    const never = load(OFF, [], { gtm: true });
    never.advance(1400);
    const early = never.beacons.length;
    never.advance(400);
    t('C5 _fbp never appears (blocked pixel): the event is still sent, at most ~1.5s late, without fbp', early === 0 && never.beacons.length === 1 && never.beacons[0].fbp === undefined && never.beacons[0].at - T0 <= 1600, { early, beacons: never.beacons });

    t('C6 no pixel, no GTM (nothing will ever set _fbp): sent immediately, no wait', load(OFF, [], {}).beacons.length === 1);
    const click = load(OFF, [], { cookies: { _fbp: 'fb.1.1700000000000.111' }, search: '?fbclid=IwAR123', gtm: true });
    t('C7 landing with fbclid but _fbc not written yet: waits for it', click.beacons.length === 0);
    click.cookies._fbc = 'fb.1.1700000000456.IwAR123'; click.advance(100);
    t('C8 then sends with both fbp and fbc', click.beacons.length === 1 && click.beacons[0].fbc === 'fb.1.1700000000456.IwAR123' && click.beacons[0].fbp === 'fb.1.1700000000000.111');

    const leaving = load(OFF, [], { gtm: true });
    leaving.fireWindow('pagehide', {});
    t('C9 the user leaves while an event is waiting: pagehide flushes it immediately', leaving.beacons.length === 1);
    const hidden = load(OFF, [], { gtm: true }); hidden.hide();
    t('C10 tab hidden while waiting: flushed immediately', hidden.beacons.length === 1);
    t('C11 nothing is sent twice by the timer after a flush', (() => { const l = load(OFF, [], { gtm: true }); l.fireWindow('pagehide', {}); l.advance(3000); return l.beacons.length === 1; })());
    const throttled = load(OFF, [], { gtm: true, minTimer: 1000 });
    throttled.advance(3000);
    t('C13 background tab (timers clamped to 1s): the wait is bounded by elapsed TIME, not by the number of polls -- sent within ~2s, not ~15s', throttled.beacons.length === 1 && throttled.beacons[0].at - T0 <= 2000, throttled.beacons.map((b) => b.at - T0));
    const inBackground = load(OFF, [], { gtm: true, hidden: true });
    t('C14 page loaded in a hidden tab: no waiting at all, sent immediately', inBackground.beacons.length === 1 && inBackground.beacons[0].at === T0);
    const realSnippet = load(OFF, [], { dataLayerSeed: [{ 'gtm.start': T0, event: 'gtm.js' }] });
    const lookalike = load(OFF, [], { dataLayerSeed: [{ event: 'view_item', label: 'gtm.start', 'gtm.start_x': 1 }] });
    t('C15 GTM is recognised by the gtm.js event the loader pushes: the real snippet makes the server copy wait, an unrelated entry does not', realSnippet.beacons.length === 0 && lookalike.beacons.length === 1, { real: realSnippet.beacons.length, lookalike: lookalike.beacons.length });
    t('C12 an invalid cookie value is still just forwarded as text by the script (PHP validates the format)', (() => { const l = load(OFF, [], { cookies: { _fbp: 'garbage' } }); return l.beacons[0].fbp === 'garbage'; })());
}

/* ---------------------------------------------- Phase 1: catalog ids and GTM-less AddToCart */
{
    /* a variation add: the posted id (43) is the variation, the response carries the parent's catalog id (42) */
    const variation = () => Object.assign(item('HM-VHP-01', 2, 100), { sst_catalog_id: '42' });

    const e = load(OFF, [], READY);
    const productData = variation();
    const fields = e.track(button({ formId: 43 }), productData);
    const atc = ofType(e, 'AddToCart');
    t('P1 AddToCart uses the catalog id from the response on BOTH halves (browser fields and server copy), not the posted variation id', fields.content_ids.join() === '42' && fields.contents[0].id === '42' && atc[0].custom_data.content_ids.join() === '42' && fields.event_id === atc[0].event_id, { fields, atc });
    t('P2 the catalog key is removed from the item before the override pushes items[] (GA4 unchanged)', !('sst_catalog_id' in productData) && productData.item_id === 'HM-VHP-01', productData);
    t('P3 no catalog id in the response (older core / other route): falls back to the posted id', e.track(button({ dataId: 16 }), item('X', 1, 1)).content_ids.join() === '16');

    const bought = load(OFF, [], { href: 'https://shop.test/products/a', cookies: READY.cookies });
    bought.ajax(request(43, 2), { error: false, data: { next_url: 'https://shop.test/checkout/tok', extra_data: variation() } });
    const c = consume(bought.storage);
    const push = dl(c, 'add_to_cart');
    t('P4 Buy Now of a variation: catalog id on the dataLayer push and the server copy, same event_id, and items[] carries no catalog key', push.length === 1 && push[0].content_ids.join() === '42' && ofType(c, 'AddToCart')[0].custom_data.content_ids.join() === '42' && push[0].event_id === ofType(c, 'AddToCart')[0].event_id && !('sst_catalog_id' in push[0].items[0]), push);

    /* no GTM on the page: core renders no gtm-script, so nothing calls trackAddToCart -- the script handles the confirmed add itself */
    const bare = load(OFF, [], READY);
    bare.fireDocument('ecommerce.cart.added', { detail: { element: button({ dataId: 43 }), extraData: variation() } });
    const bareAtc = ofType(bare, 'AddToCart');
    t('P5 GTM-less store: a confirmed add (ecommerce.cart.added) sends exactly one AddToCart with catalog id, quantity and value', bareAtc.length === 1 && bareAtc[0].custom_data.content_ids.join() === '42' && bareAtc[0].custom_data.contents[0].quantity === 2 && bareAtc[0].custom_data.value === 200, bareAtc);
    const bareOn = load(ON, [], Object.assign({ fbq: true }, READY));
    bareOn.fireDocument('ecommerce.cart.added', { detail: { element: button({ dataId: 43 }), extraData: variation() } });
    const fb = bareOn.fbqCalls.filter((call) => call[1] === 'AddToCart');
    t('P6 GTM-less store with the plugin managing Meta: one fbq AddToCart whose eventID equals the server copy', fb.length === 1 && fb[0][3].eventID === ofType(bareOn, 'AddToCart')[0].event_id && fb[0][2].content_ids.join() === '42', fb);
    bare.fireDocument('ecommerce.cart.added', { detail: { element: button({ dataId: 43 }), extraData: variation() } });
    t('P7 the same product reported twice within 1s (theme double dispatch) is one AddToCart, like the GTM path', ofType(bare, 'AddToCart').length === 1);
    bare.advance(1001);
    bare.fireDocument('ecommerce.cart.added', { detail: { element: button({ dataId: 43 }), extraData: variation() } });
    t('P8 a later confirmed add of the same product is a new AddToCart with a new id', ofType(bare, 'AddToCart').length === 2 && new Set(ofType(bare, 'AddToCart').map((b) => b.event_id)).size === 2);

    /* GTM page: the override owns confirmed adds (it calls trackAddToCart), so the fallback must stay silent */
    const gtm = load(OFF, [], READY);
    gtm.sandbox.botbleSstCartBridge = true;
    gtm.fireDocument('ecommerce.cart.added', { detail: { element: button({ dataId: 43 }), extraData: variation() } });
    const overrideFields = gtm.track(button({ dataId: 43 }), variation());
    t('P9 with the gtm-script override on the page one confirmed add is ONE AddToCart (the override path), never two', ofType(gtm, 'AddToCart').length === 1 && ofType(gtm, 'AddToCart')[0].event_id === overrideFields.event_id);
    t('P10 an event without product data (e.g. a failed or foreign dispatch) sends nothing', (() => { const f = load(OFF, [], READY); f.fireDocument('ecommerce.cart.added', {}); f.fireDocument('ecommerce.cart.added', { detail: {} }); return ofType(f, 'AddToCart').length === 0; })());
}

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
