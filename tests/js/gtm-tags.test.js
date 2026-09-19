'use strict';

/*
 * Runs the JavaScript of every Meta tag in docs/gtm/meta-dedup-container.json against the plugin's real output and proves the
 * browser fbq call and the server copy carry the same event_name and the same event_id, with equal payload.
 *
 * What is real: the tag JavaScript (executed verbatim), the dataLayer events (PageView / AddToCart are produced by the real
 * storefront script; view_item / begin_checkout / purchase are the exact pushes Botble rendered in tests/Feature/
 * MetaDeduplicationTest.php) and the server payload the plugin would post.
 * What is EMULATED: Google Tag Manager itself. A tiny evaluator applies the two trigger filter kinds the fragment uses
 * (Custom Event name, Match RegEx on the event_id variable) and substitutes {{variables}} as JavaScript literals, the way GTM
 * does inside Custom HTML. It does not prove GTM's own trigger engine -- preview the container in GTM before publishing.
 * It DOES model the one GTM behaviour that matters here: the data model is persistent. Every key of every push stays until a
 * later push overwrites it, and a Data Layer Variable reads that merged state, not the push that fired the trigger. A push
 * that omits event_id therefore reads back the last one anything left behind (see the "real pages" section below).
 *
 * usage: node gtm-tags.test.js <fixtures.json> <dir with manage-off.js>
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { makeEnv, button } = require('./harness');

const fixtures = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const OFF = path.join(process.argv[3], 'manage-off.js');
const container = JSON.parse(fs.readFileSync(path.join(__dirname, '../../docs/gtm/meta-dedup-container.json'), 'utf8')).containerVersion;
const READY = { cookies: { _fbp: 'fb.1.1700000000000.111' } };
let passed = 0;
let failed = 0;

function t(name, condition, detail) {
    if (condition) { passed++; console.log('PASS ' + name); } else { failed++; console.log('FAIL ' + name + '  -> ' + JSON.stringify(detail)); }
}

const variableKey = {};
container.variable.forEach((variable) => { variableKey[variable.name] = variable.parameter.find((p) => p.key === 'name').value; });

function matches(trigger, event) {
    const eventName = trigger.customEventFilter[0].parameter[1].value;

    if (event.event !== eventName) return false;

    return (trigger.filter || []).every((filter) => {
        const variable = filter.parameter[0].value.replace(/^\{\{|\}\}$/g, '');
        const value = event[variableKey[variable]];

        return filter.type === 'MATCH_REGEX' ? new RegExp(filter.parameter[1].value).test(value === undefined ? '' : String(value)) : false;
    });
}

/* the fbq('track') calls the container's tags make for one dataLayer event */
function fire(event) {
    const calls = [];

    container.trigger.filter((trigger) => matches(trigger, event)).forEach((trigger) => {
        container.tag.filter((tag) => tag.firingTriggerId.includes(trigger.triggerId)).forEach((tag) => {
            const html = tag.parameter.find((p) => p.key === 'html').value;
            const code = html.replace(/<\/?script>/g, '').replace(/\{\{([^}]+)\}\}/g, (all, name) => {
                const literal = JSON.stringify(event[variableKey[name]]);

                return literal === undefined ? 'undefined' : literal;
            });

            vm.runInNewContext(code, { fbq: (...args) => calls.push({ tag: tag.name, args }), window: { fbq: true }, Number, String });
        });
    });

    return calls.map((call) => ({ tag: call.tag, name: call.args[1], params: call.args[2], eventID: call.args[3] && call.args[3].eventID }));
}

/* GTM's persistent data model: one instance per page load; push() returns the fbq calls that push caused */
function gtmPage() {
    const model = {};
    const calls = [];

    return {
        calls,
        model,
        push(entry) {
            Object.keys(entry).forEach((key) => { if (entry[key] !== undefined) model[key] = entry[key]; });

            if (entry.event === undefined) return [];

            const fired = fire(Object.assign({}, model, { event: entry.event }));
            calls.push(...fired);

            return fired;
        },
    };
}

/* PageView and AddToCart: real storefront script output */
{
    const env = makeEnv(OFF, Object.assign({ href: 'https://shop.test/products/a' }, READY));
    const view = env.pushes.filter((p) => p.event === 'page_view');
    const server = env.beacons.filter((b) => b.event_name === 'PageView');
    const calls = fire(view[0]);

    t('G1 page_view: exactly one Meta - PageView tag fires', calls.length === 1 && calls[0].tag === 'SST Meta - PageView' && calls[0].name === 'PageView', calls);
    t('G2 PageView: browser eventID === server event_id (exact) and same event_name', calls[0].eventID === server[0].event_id && calls[0].name === server[0].event_name, { browser: calls[0].eventID, server: server[0].event_id });

    const fields = env.track(button({ formId: 16 }), { item_id: 'SKU', quantity: 3, price: 340 });
    const addToCartServer = env.beacons.filter((b) => b.event_name === 'AddToCart');
    t('G3 the new tags never fire on add_to_cart (the existing Meta AddToCart tag owns it)', fire(Object.assign({ event: 'add_to_cart' }, fields)).length === 0);
    t('G4 the event_id the existing AddToCart tag reads equals the server copy, exactly one server AddToCart', addToCartServer.length === 1 && fields.event_id === addToCartServer[0].event_id, { fields, addToCartServer });

    /* the Meta AddToCart tag published today in GTM (container version 6), verbatim, run against the push the plugin now emits */
    const published = '(function(){var a={{content_ids}},c={{contents}},d={{value}},e={{currency}},b={{event_id}};window.fbq&&b&&a&&fbq("track","AddToCart",{content_ids:a,content_type:"product",contents:c,value:Number(d)||0,currency:e||"BDT"},{eventID:String(b)})})();';
    const push = Object.assign({ event: 'add_to_cart', currency: 'USD', value: 1020, items: [{ item_id: 'SKU', quantity: 3, price: 340 }] }, fields);
    const published_calls = [];
    vm.runInNewContext(published.replace(/\{\{([^}]+)\}\}/g, (all, name) => JSON.stringify(push[name]) || 'undefined'), { fbq: (...args) => published_calls.push(args), window: { fbq: true }, Number, String });

    t('G16 the published v6 Meta AddToCart tag still fires exactly once on the new push, with eventID === the server event_id', published_calls.length === 1 && published_calls[0][1] === 'AddToCart' && published_calls[0][3].eventID === addToCartServer[0].event_id, published_calls);
    t('G17 and its payload equals the server custom_data (content_ids, contents, value, currency)', JSON.stringify(published_calls[0][2].content_ids) === JSON.stringify(addToCartServer[0].custom_data.content_ids) && JSON.stringify(published_calls[0][2].contents) === JSON.stringify(addToCartServer[0].custom_data.contents) && published_calls[0][2].value === addToCartServer[0].custom_data.value && published_calls[0][2].currency === addToCartServer[0].custom_data.currency, { browser: published_calls[0][2], server: addToCartServer[0].custom_data });
}

/* view_item / begin_checkout / purchase: the pushes Botble rendered, from the PHP test */
function checkPush(label, key, name, keys, push) {
    const { descriptor, suppressedPush } = fixtures[key];
    const calls = fire(Object.assign({ event: name }, push));
    const server = descriptor;

    t('G5 ' + label + ': exactly one Meta tag fires for the enriched push', calls.length === 1 && calls[0].tag === 'SST Meta - ' + label, calls);
    t('G6 ' + label + ': same event_name on both sides', calls[0].name === label && server.event_name === label);
    t('G7 ' + label + ': browser eventID === server event_id (exact string)', calls[0].eventID === server.event_id && calls[0].eventID === push.event_id, { browser: calls[0].eventID, server: server.event_id });
    t('G8 ' + label + ': browser payload equals the server custom_data (ids, contents, currency...)', keys.every((k) => JSON.stringify(calls[0].params[k]) === JSON.stringify(server.custom_data[k])), { browser: calls[0].params, server: server.custom_data });
    t('G9 ' + label + ': browser value === server value', calls[0].params.value === Number(server.custom_data.value), { browser: calls[0].params.value, server: server.custom_data.value });
    t('G10 ' + label + ': a repeat visit (push without event_id) fires no Meta tag', fire(Object.assign({ event: name }, suppressedPush)).length === 0);
}

checkPush('ViewContent', 'viewContent', 'view_item', ['content_ids', 'contents', 'content_name', 'currency'], fixtures.viewContent.push);
checkPush('InitiateCheckout', 'initiateCheckout', 'begin_checkout', ['content_ids', 'contents', 'num_items', 'currency'], fixtures.initiateCheckout.push);

t('G11 the theme\'s bare purchase push (no event_id, GA4 "ecommerce" object) does not fire Meta - Purchase', fire({ event: 'purchase', ecommerce: { transaction_id: '#1' } }).length === 0);
t('G12 unrelated events fire nothing', fire({ event: 'gtm.js' }).length === 0 && fire({ event: 'view_item_list' }).length === 0);
t('G13 the fragment has 4 tags, 4 triggers, 9 variables and no AddToCart tag (the existing one keeps working)', container.tag.length === 4 && container.trigger.length === 4 && container.variable.length === 9 && !container.tag.some((tag) => /AddToCart/.test(tag.name)));
t('G14 every trigger id referenced by a tag exists', container.tag.every((tag) => tag.firingTriggerId.every((id) => container.trigger.some((trigger) => trigger.triggerId === id))));
t('G15 no hard-coded pixel id / currency / container id in any tag', !container.tag.some((tag) => /\b\d{15}\b|BDT|GTM-[A-Z0-9]{6,}/.test(JSON.stringify(tag))) );

/*
 * REAL PAGES, in the order the browser runs them: (1) the inline dataLayer push Botble renders while the HTML is parsed,
 * (2) the storefront script's own pushes at DOMContentLoaded, (3) whatever the theme pushes on window load. On the
 * thank-you page (3) is Botble's google-ads-conversion partial: a SECOND, id-less `purchase`.
 * Before releaseMetaFields() the page_view id from (2) was still in GTM's model when (3) arrived, so the Purchase trigger
 * ("event_id is not empty") passed and a second browser Purchase went to Meta carrying a PageView id.
 */
function realPage(corePush, coreEvent, options = {}) {
    let file = OFF;

    if (options.pageEvents) {
        file = path.join(process.argv[3], 'variant-' + process.pid + '.js');
        fs.writeFileSync(file, fs.readFileSync(OFF, 'utf8').replace(/var pageEvents = .*?;$/m, () => 'var pageEvents = ' + JSON.stringify(options.pageEvents) + ';'));
    }

    const env = makeEnv(file, { href: 'https://shop.test/checkout/tok/success', path: '/checkout/tok/success', readyState: 'loading', cookies: READY.cookies, storage: options.storage });

    if (options.pageEvents) fs.unlinkSync(file);

    const gtm = gtmPage();

    if (corePush) gtm.push(Object.assign({ event: coreEvent }, corePush));

    env.fireDocument('DOMContentLoaded', {});
    env.pushes.filter((entry) => options.keepReleases !== false || entry.event).forEach((entry) => gtm.push(entry));

    if (options.bareLoadPush) gtm.push(options.bareLoadPush);

    return { env, gtm, meta: gtm.calls.map((call) => ({ name: call.name, id: call.eventID })) };
}

const bare = { event: 'purchase', ecommerce: { transaction_id: '#1', value: 100, currency: 'USD', items: [{ item_id: 'SKU' }] } };
const purchaseFixture = fixtures.purchase;
const orderCode = purchaseFixture.descriptor.event_id;
const approved = { event_name: 'Purchase', event_id: orderCode, custom_data: purchaseFixture.descriptor.custom_data, server_copy: false };
const thankYou = realPage(purchaseFixture.push, 'purchase', { pageEvents: [approved], bareLoadPush: bare });
const scriptPurchase = Object.assign({}, thankYou.env.pushes.find((entry) => entry.event === 'purchase'));

t('P0 the core purchase push carries blank Meta keys (it is inline HTML a history restore would replay), the id rides on the script push only', purchaseFixture.push.event_id === '' && scriptPurchase.event_id === orderCode, { core: purchaseFixture.push.event_id, script: scriptPurchase.event_id });
checkPush('Purchase', 'purchase', 'purchase', ['content_ids', 'contents', 'order_id', 'currency'], scriptPurchase);
const purchases = thankYou.meta.filter((call) => call.name === 'Purchase');
const pageViews = thankYou.meta.filter((call) => call.name === 'PageView');
const pageViewServer = thankYou.env.beacons.filter((b) => b.event_name === 'PageView');

t('P1 thank-you page (core push, page_view, Botble\'s id-less load-time purchase): exactly ONE browser Purchase', purchases.length === 1, thankYou.meta);
t('P2 that Purchase carries the order code, exactly the server Purchase event_id', purchases[0] && purchases[0].id === orderCode && orderCode === purchaseFixture.descriptor.event_id, { browser: purchases[0], server: purchaseFixture.descriptor.event_id });
t('P3 the browser PageView keeps its own id, the same one its server copy carries', pageViews.length === 1 && pageViews[0].id === pageViewServer[0].event_id && /^sst_PageView_/.test(pageViews[0].id), { pageViews, pageViewServer });
t('P4 no browser Purchase ever carries a PageView / ViewContent / AddToCart / InitiateCheckout id', thankYou.meta.filter((call) => call.name === 'Purchase').every((call) => !/^sst_/.test(call.id)), thankYou.meta);

const control = gtmPage();
control.push({ event: 'page_view', event_id: 'sst_PageView_1_abcdefgh' });
control.push(Object.assign({}, scriptPurchase, { event_id: undefined }));
const controlPurchases = control.calls.filter((call) => call.name === 'Purchase');
t('P5 control (a purchase push that OMITS event_id after a page_view = the phantom-Purchase bug): this test DOES catch it -- a Purchase carrying the PageView id', controlPurchases.length === 1 && /^sst_PageView_/.test(controlPurchases[0].eventID), control.calls);

const reloaded = realPage(purchaseFixture.suppressedPush, 'purchase', { bareLoadPush: bare });
t('P6 reloading the thank-you page: no browser Purchase at all (the guarded push carries blank keys), PageView still exactly one', reloaded.meta.filter((call) => call.name === 'Purchase').length === 0 && reloaded.meta.filter((call) => call.name === 'PageView').length === 1, reloaded.meta);

const pages = [];

for (const [label, key, name] of [['ViewContent', 'viewContent', 'view_item'], ['InitiateCheckout', 'initiateCheckout', 'begin_checkout']]) {
    const page = realPage(fixtures[key].push, name, { bareLoadPush: { event: name, ecommerce: { items: [] } } });
    const own = page.meta.filter((call) => call.name === label);
    const server = fixtures[key].descriptor;
    pages.push(page);

    t('P7 ' + label + ' page: exactly one browser ' + label + ', eventID === the server event_id, never a PageView id', own.length === 1 && own[0].id === server.event_id && /^sst_/.test(own[0].id) && !/^sst_PageView_/.test(own[0].id), page.meta);
    t('P8 ' + label + ' page: an id-less repeat of the same event (theme / partial pushing it again) fires no second Meta ' + label, own.length === 1, page.meta);
}

/* an AddToCart, then any id-less push of another event on the same page load (quick view, a theme re-push...) */
for (const released of [true, false]) {
    const env = makeEnv(OFF, { href: 'https://shop.test/products/a', readyState: 'complete', cookies: READY.cookies });
    const gtm = gtmPage();
    const start = env.pushes.length;
    const fields = env.track(button({ formId: 16 }), { item_id: 'SKU', quantity: 1, price: 340 });

    gtm.push(Object.assign({ event: 'add_to_cart', items: [{ item_id: 'SKU' }] }, fields));
    if (released) env.advance(0);
    env.pushes.slice(start).forEach((entry) => gtm.push(entry));
    gtm.push({ event: 'view_item', ecommerce: { items: [{ item_id: 'OTHER' }] } });

    const viewContent = gtm.calls.filter((call) => call.name === 'ViewContent');
    t(released ? 'P10 AddToCart then an id-less view_item on the same page: no ViewContent is sent under the AddToCart id' : 'P11 control (no release after the add): the same sequence DOES send a ViewContent under the AddToCart id, so P10 is a real test', released ? viewContent.length === 0 : viewContent.length === 1 && /^sst_AddToCart_/.test(viewContent[0].eventID), gtm.calls);
}

t('P9 every browser Meta event on every page kind carries an id of its own type: PageView sst_PageView_*, ViewContent sst_ViewContent_*, InitiateCheckout sst_InitiateCheckout_*, Purchase the order code', pages.concat([thankYou]).every((page) => page.meta.every((call) => (call.name === 'Purchase' ? call.id === orderCode : new RegExp('^sst_' + call.name + '_').test(call.id)))), pages.map((page) => page.meta));

/*
 * PURCHASE PROTECTION: what GTM does on the kinds of thank-you page the plugin can now produce.
 *  approved, revisit (no core push, the session flag is gone): the script pushes the purchase itself
 *  approved, same session (core pushed, its Meta keys blank):  the script still pushes the one id-bearing purchase
 *  NOT approved (payment pending / denied / already claimed):  a blank core push and no descriptor
 */
const revisit = realPage(null, null, { pageEvents: [approved], bareLoadPush: bare });
const revisitPurchases = revisit.meta.filter((call) => call.name === 'Purchase');
t('PP1 approved revisit (no core push): exactly ONE browser Purchase, id = the order code, even with the id-less load-time purchase of core after it', revisitPurchases.length === 1 && revisitPurchases[0].id === orderCode, revisit.meta);
const revisitCall = revisit.gtm.calls.find((call) => call.name === 'Purchase');
t('PP2 and it carries the same value and contents the server sends, with exactly one PageView of its own id', !!revisitCall && JSON.stringify(revisitCall.params.contents) === JSON.stringify(approved.custom_data.contents) && revisitCall.params.value === approved.custom_data.value && revisit.meta.filter((call) => call.name === 'PageView').length === 1, revisit.meta);
t('PP3 no browser Purchase ever inherits a PageView id (the release blanks the keys after the plugin push)', revisit.meta.filter((call) => call.name === 'Purchase').every((call) => !/^sst_/.test(call.id)), revisit.meta);

const sameSession = realPage(purchaseFixture.push, 'purchase', { pageEvents: [approved], bareLoadPush: bare });
t('PP4 approved, same session (core pushes with blank Meta keys, the script pushes the id): exactly ONE Purchase, carrying the order code', sameSession.meta.filter((call) => call.name === 'Purchase').length === 1 && sameSession.meta.find((call) => call.name === 'Purchase').id === orderCode, sameSession.meta);

const tab = new Map();
const firstVisit = realPage(null, null, { pageEvents: [approved], bareLoadPush: bare, storage: tab });
const restored = realPage(null, null, { pageEvents: [approved], bareLoadPush: bare, storage: tab });
t('PP5 the same cached page re-run in the same tab (Back / Forward restore): ONE Purchase the first time, ZERO on the replay', firstVisit.meta.filter((call) => call.name === 'Purchase').length === 1 && restored.meta.filter((call) => call.name === 'Purchase').length === 0, { first: firstVisit.meta, restored: restored.meta });

const notApproved = realPage(purchaseFixture.suppressedPush, 'purchase', { pageEvents: [], bareLoadPush: bare });
t('PP6 NOT approved (payment pending / denied / already claimed): a blank core push, no descriptor and an id-less load push give ZERO Meta Purchases, PageView still exactly one', notApproved.meta.filter((call) => call.name === 'Purchase').length === 0 && notApproved.meta.filter((call) => call.name === 'PageView').length === 1, notApproved.meta);

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
