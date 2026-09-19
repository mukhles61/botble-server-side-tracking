'use strict';

/*
 * Runs docs/gtm/ga4-ecommerce-container.json (the GA4 view_item / begin_checkout import fragment) against the plugin's real dataLayer
 * pushes. usage: node ga4-container.test.js <fixtures.json>
 *
 * What is real: the fragment, and the pushes -- view_item / begin_checkout / purchase are the exact objects Botble rendered in
 * tests/Feature/Ga4CheckoutContractTest.php (after the plugin's own enrichment).
 * What is EMULATED: Google Tag Manager. The evaluator applies the trigger kinds the fragment uses (Custom Event name, Match RegEx on a
 * Data Layer Variable) and models the one GTM behaviour that matters for the dedup gate: the data model is PERSISTENT -- a Data Layer
 * Variable reads the merged state of every push so far, so a repeat push has to carry an explicit blank event_id to close the gate.
 * It does not prove GTM's own trigger engine: preview the container in GTM before publishing.
 */

const fs = require('fs');
const path = require('path');

const fixtures = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const read = (file) => JSON.parse(fs.readFileSync(path.join(__dirname, '../../docs/gtm/' + file), 'utf8')).containerVersion;
const ga4 = read('ga4-ecommerce-container.json');
const meta = read('meta-dedup-container.json');
let passed = 0;
let failed = 0;

function t(name, condition, detail) {
    if (condition) { passed++; console.log('PASS ' + name); } else { failed++; console.log('FAIL ' + name + '  -> ' + JSON.stringify(detail)); }
}

const variableKey = {};
ga4.variable.filter((variable) => variable.type === 'v').forEach((variable) => { variableKey[variable.name] = variable.parameter.find((p) => p.key === 'name').value; });

function firing(trigger, state, event) {
    if (trigger.customEventFilter[0].parameter[1].value !== event) return false;

    return (trigger.filter || []).every((filter) => {
        const variable = filter.parameter[0].value.replace(/^\{\{|\}\}$/g, '');
        const value = state[variableKey[variable]];

        return filter.type === 'MATCH_REGEX' && new RegExp(filter.parameter[1].value).test(value === undefined ? '' : String(value));
    });
}

/* one GTM session: pushes merge into a persistent model; every push fires the GA4 tags whose trigger matches */
function session() {
    const state = {};
    const sent = [];

    return {
        sent,
        push(push) {
            Object.assign(state, push);

            ga4.trigger.filter((trigger) => firing(trigger, state, push.event)).forEach((trigger) => {
                ga4.tag.filter((tag) => tag.firingTriggerId.includes(trigger.triggerId)).forEach((tag) => {
                    const params = {};
                    tag.parameter.find((p) => p.key === 'eventSettingsTable').list.forEach((row) => {
                        const name = row.map.find((m) => m.key === 'parameter').value;
                        const variable = row.map.find((m) => m.key === 'parameterValue').value.replace(/^\{\{|\}\}$/g, '');
                        params[name] = state[variableKey[variable]];
                    });
                    sent.push({ name: tag.parameter.find((p) => p.key === 'eventName').value, params });
                });
            });
        },
    };
}

const named = (list, name) => list.filter((event) => event.name === name);

/* ---------------------------------------------------------------- view_item */
{
    const gtm = session();
    gtm.push(fixtures.viewItem);
    const sent = named(gtm.sent, 'view_item');
    t('G1 one product view sends exactly one GA4 view_item', gtm.sent.length === 1 && sent.length === 1, gtm.sent);
    t('G2 view_item carries the store currency, a numeric value and the items array core built', sent[0].params.currency === fixtures.viewItem.currency && typeof sent[0].params.value === 'number' && sent[0].params.value === fixtures.viewItem.value && JSON.stringify(sent[0].params.items) === JSON.stringify(fixtures.viewItem.items), sent[0]);
    t('G3 every view_item item has an item_id', Array.isArray(sent[0].params.items) && sent[0].params.items.length > 0 && sent[0].params.items.every((item) => item.item_id !== undefined && item.item_id !== ''), sent[0].params.items);
}

{
    const gtm = session();
    gtm.push(fixtures.viewItem);
    gtm.push(fixtures.viewItemReload);
    t('G4 a reloaded product page IS a new product view: GA4 view_item is sent again (it does not depend on the Meta event id)', named(gtm.sent, 'view_item').length === 2, gtm.sent);
}

{
    const gtm = session();
    const withoutId = Object.assign({}, fixtures.viewItem);
    delete withoutId.event_id;
    gtm.push(withoutId);
    t('G5 view_item still reaches GA4 when Meta event ids are switched off (no event_id on the push)', named(gtm.sent, 'view_item').length === 1, gtm.sent);
}

/* ------------------------------------------------------------ begin_checkout */
{
    const gtm = session();
    gtm.push(fixtures.pageView);
    gtm.push(fixtures.checkoutFirst);
    const sent = named(gtm.sent, 'begin_checkout');
    t('G6 the first render of a checkout sends exactly one GA4 begin_checkout', sent.length === 1 && gtm.sent.length === 1, gtm.sent);
    t('G7 begin_checkout carries currency, checkout value and the items (item_id, quantity)', sent[0].params.currency === fixtures.checkoutFirst.currency && sent[0].params.value === fixtures.checkoutFirst.value && sent[0].params.items.length > 0 && sent[0].params.items.every((item) => item.item_id !== undefined && item.quantity !== undefined), sent[0]);
}

{
    const gtm = session();
    gtm.push(fixtures.pageView);
    gtm.push(fixtures.checkoutFirst);
    gtm.push(fixtures.pageView);
    gtm.push(fixtures.checkoutReload);
    gtm.push(fixtures.pageView);
    gtm.push(fixtures.checkoutReload);
    t('G8 reloading the same checkout (core pushes begin_checkout again, event_id blank) sends NO further GA4 begin_checkout', named(gtm.sent, 'begin_checkout').length === 1, gtm.sent);
}

{
    const gtm = session();
    gtm.push(fixtures.pageView);
    gtm.push(fixtures.checkoutReload);
    t('G9 a reload push is blocked even when an earlier PageView left its event_id in GTM\'s persistent model (the blank id overrides it)', gtm.sent.length === 0 && fixtures.checkoutReload.event_id === '', { sent: gtm.sent, id: fixtures.checkoutReload.event_id });
}

{
    const gtm = session();
    gtm.push(fixtures.checkoutFirst);
    gtm.push(fixtures.checkoutChangedCart);
    t('G10 a different cart is a new checkout: it sends its own GA4 begin_checkout', named(gtm.sent, 'begin_checkout').length === 2 && gtm.sent[1].params.value === fixtures.checkoutChangedCart.value, gtm.sent);
}

t('G11 the repeat push is still fully rendered for every other consumer: only the id is blank, value and items are intact', fixtures.checkoutReload.value === fixtures.checkoutFirst.value && JSON.stringify(fixtures.checkoutReload.items) === JSON.stringify(fixtures.checkoutFirst.items), { first: fixtures.checkoutFirst.value, reload: fixtures.checkoutReload.value });

/* ------------------------------------------------------- purchase: server-only */
{
    const gtm = session();
    [fixtures.pageView, fixtures.purchase, fixtures.pageView, fixtures.purchaseIdless, fixtures.purchaseRepeat, fixtures.purchaseIdless].forEach((push) => gtm.push(push));
    t('G12 GA4 purchase is server-only by design: none of the purchase pushes (first, id-less, reloaded) fires a GA4 tag from this fragment', gtm.sent.length === 0, gtm.sent);
}

t('G13 the fragment contains no purchase tag or trigger, and no page_view tag (GA4 counts page_view itself)', !ga4.tag.some((tag) => /purchase|page_view/.test(tag.parameter.find((p) => p.key === 'eventName').value)) && !ga4.trigger.some((trigger) => /purchase|page_view/.test(trigger.customEventFilter[0].parameter[1].value)), ga4.tag.map((tag) => tag.name));

/* ------------------------------------------------------------ fragment hygiene */
{
    const ids = (container) => [].concat(container.tag.map((x) => 'tag' + x.tagId), container.trigger.map((x) => 'trigger' + x.triggerId), container.variable.map((x) => 'variable' + x.variableId));
    const names = (container) => [].concat(container.tag, container.trigger, container.variable).map((x) => x.name);

    t('G14 no id and no name collides with the Meta fragment, so both merge into one workspace', ids(ga4).every((id) => !ids(meta).includes(id)) && names(ga4).every((name) => !names(meta).includes(name)), { ids: ids(ga4).filter((id) => ids(meta).includes(id)), names: names(ga4).filter((name) => names(meta).includes(name)) });

    const used = [];
    JSON.stringify(ga4).replace(/\{\{([^}]+)\}\}/g, (all, name) => { used.push(name); return all; });
    const defined = ga4.variable.map((variable) => variable.name).concat(['_event']);
    t('G15 every {{variable}} the tags and triggers use is defined in the fragment', used.every((name) => defined.includes(name)), used.filter((name) => !defined.includes(name)));

    const measurement = ga4.variable.find((variable) => variable.name === 'SST GA4 - Measurement ID');
    t('G16 the Measurement ID is one constant variable holding a placeholder, never a real id', measurement && measurement.type === 'c' && /^G-X+$/.test(measurement.parameter[0].value) && ga4.tag.every((tag) => tag.parameter.find((p) => p.key === 'measurementIdOverride').value === '{{SST GA4 - Measurement ID}}'), measurement);
    t('G17 the fragment names no site, container or property of any shop', !/hafsa|GTM-[A-Z0-9]{6,}|G-[A-Z0-9]{8,}/i.test(JSON.stringify(ga4).replace('GTM-XXXXXXX', '').replace('G-XXXXXXXXXX', '')), 'contains a real id');
}

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
