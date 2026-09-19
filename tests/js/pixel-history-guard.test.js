'use strict';

/*
 * Behaviour of the <head> snippet printed by MetaPixelHistoryGuard, executed verbatim in Node.
 * usage: node pixel-history-guard.test.js <file containing the snippet's JavaScript>
 *
 * The snippet must (a) flag the fbq function with Meta's `disablePushState` however and whenever fbq gets created, before
 * the pixel can read it, and (b) never change what fbq is: same function object, same properties, no wrapping.
 */

const fs = require('fs');
const vm = require('vm');

const code = fs.readFileSync(process.argv[2], 'utf8');
let passed = 0;
let failed = 0;

function t(name, condition, detail) {
    if (condition) { passed++; console.log('PASS ' + name); } else { failed++; console.log('FAIL ' + name + '  -> ' + JSON.stringify(detail)); }
}

function page(prepare) {
    const sandbox = { console };
    sandbox.window = sandbox;
    if (prepare) prepare(sandbox);
    vm.createContext(sandbox);
    vm.runInContext(code, sandbox);

    return sandbox;
}

/* Meta's own base snippet, as printed by Botble's native Pixel and by a GTM Custom HTML tag */
const baseSnippet = "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];}(window,{},'script','x');";

{
    const w = page();
    vm.runInContext(baseSnippet, w);
    t('H1 fbq created afterwards by Meta\'s base snippet is flagged with disablePushState before any init', typeof w.fbq === 'function' && w.fbq.disablePushState === true, typeof w.fbq);
    t('H2 window.fbq is the very function the snippet created (identity preserved, not wrapped)', w.fbq === w._fbq);
    t('H3 the snippet\'s own properties survive (push, loaded, version, queue) and calls still queue', w.fbq.loaded === true && w.fbq.version === '2.0' && Array.isArray(w.fbq.queue) && (w.fbq('init', '1'), w.fbq.queue.length === 1));
    vm.runInContext(baseSnippet, w);
    t('H4 a second base snippet still sees an existing fbq and does not replace it', w.fbq === w._fbq && w.fbq.queue.length === 1);
}

{
    const w = page();
    vm.runInContext("(function(b,a){b.fbq||(a=b.fbq=function(){a.queue.push(arguments)},b._fbq||(b._fbq=a),a.push=a,a.loaded=!0,a.queue=[])})(window);", w);
    t('H5 GTM Custom HTML base style (b.fbq||(a=b.fbq=...)) is flagged', w.fbq.disablePushState === true && w.fbq === w._fbq);
}

{
    const early = function () { };
    const w = page((sandbox) => { sandbox.fbq = early; });
    t('H6 an fbq that already exists when the snippet runs is flagged at once', w.fbq === early && early.disablePushState === true);
    const replacement = function () { };
    w.fbq = replacement;
    t('H7 if something later replaces fbq, the new function is flagged too', w.fbq === replacement && replacement.disablePushState === true);
}

{
    const w = page();
    w.fbq = undefined;
    let ok = true;
    try { w.fbq = null; w.fbq = 'not a function'; } catch (error) { ok = false; }
    t('H8 non-function assignments never throw and are stored as given', ok && w.fbq === 'not a function');
}

{
    const existing = function () { };
    let ok = true; let w;
    try {
        w = page((sandbox) => { Object.defineProperty(sandbox, 'fbq', { value: existing, configurable: false, writable: true }); });
    } catch (error) { ok = false; }
    t('H9 a non-configurable window.fbq: no error, the existing function is still flagged', ok && existing.disablePushState === true);
}

{
    const w = page();
    vm.runInContext(code, w);
    vm.runInContext(baseSnippet, w);
    t('H10 running the snippet twice is harmless', w.fbq.disablePushState === true && typeof w.fbq === 'function');
}

{
    const w = page();
    t('H11 the snippet never creates fbq itself and fires nothing', w.fbq === undefined && !('_fbq' in w));
}

/*
 * bfcache restore (Back / Forward). fbevents.js registers, outside its disablePushState check:
 *   window.addEventListener('pageshow', function (e) { e.persisted && (t.automaticPageView.trigger(), t.onPageChange()); });
 * METAPAGESHOW below is that listener character for character, copied from the live https://connect.facebook.net/en_US/fbevents.js
 * (signalsFBEventsSPANavigationUtil, pixel v2.9.403).
 */
const METAPAGESHOW = 'function(e){e.persisted&&(t.automaticPageView.trigger(),t.onPageChange())}';

/* a window whose addEventListener records what it was really given, and can dispatch events to those listeners */
function pageWithEvents() {
    const registered = [];
    const w = page((sandbox) => {
        sandbox.addEventListener = function (type, listener, options) { registered.push({ type, listener, options, self: this }); };
    });
    const dispatch = (type, event) => registered.filter((r) => r.type === type).forEach((r) => r.listener.call(w, event));

    return { w, registered, dispatch };
}

function registerMetaListener(w, counters) {
    w.__t = { automaticPageView: { trigger: () => { counters.triggers++; } }, onPageChange: () => { counters.changes++; } };
    vm.runInContext('(function (e, t) { e.addEventListener("pageshow", ' + METAPAGESHOW + ', false); })(window, window.__t);', w);
}

{
    const { w, dispatch } = pageWithEvents();
    const n = { triggers: 0, changes: 0 };
    registerMetaListener(w, n);
    dispatch('pageshow', { persisted: true });
    t('B1 a bfcache restore (persisted) no longer reaches Meta\'s automaticPageView listener', n.triggers === 0 && n.changes === 0, n);
    dispatch('pageshow', { persisted: false });
    t('B2 Meta\'s listener still behaves as before for a normal pageshow (it does nothing for persisted:false itself)', n.triggers === 0 && n.changes === 0, n);
}

{
    const { w, dispatch } = pageWithEvents();
    w.__calls = [];
    vm.runInContext('window.__spy = function (e) { window.__calls.push(e.persisted); /* automaticPageView */ }; window.addEventListener("pageshow", window.__spy);', w);
    dispatch('pageshow', { persisted: false });
    dispatch('pageshow', { persisted: true });
    const calls = w.__calls;
    t('B3 the wrapper passes a NON-persisted pageshow through to the recognised listener and blocks only persisted ones', calls.length === 1 && calls[0] === false, calls);
}

{
    const { w, registered, dispatch } = pageWithEvents();
    const own = []; const click = function () { }; const other = function () { };
    w.__own = (e) => own.push(e.persisted); w.__click = click; w.__other = other;
    vm.runInContext('window.addEventListener("pageshow", window.__own, {capture: true}); window.addEventListener("click", window.__click); window.addEventListener("pageshow", window.__other);', w);
    dispatch('pageshow', { persisted: true });
    const pageshow = registered.filter((r) => r.type === 'pageshow');
    t('B4 another pageshow listener (the theme\'s own) still receives persisted restores, same function and same options', own.length === 1 && own[0] === true && pageshow[0].listener === w.__own && pageshow[0].options.capture === true && pageshow[1].listener === w.__other);
    t('B5 listeners for other events are registered untouched (identity preserved)', registered.find((r) => r.type === 'click').listener === click);
}

{
    const { w, registered } = pageWithEvents();
    const n = { triggers: 0, changes: 0 };
    registerMetaListener(w, n);
    t('B6 addEventListener is still invoked on the real window with every original argument (only the recognised listener is replaced)', registered.length === 1 && registered[0].type === 'pageshow' && registered[0].options === false && registered[0].self === vm.runInContext('window', w));
}

{
    let ok = true; let w;
    try { w = page(); } catch (error) { ok = false; }
    t('B7 a window without addEventListener: no error and nothing is created', ok && w.addEventListener === undefined);
}

{
    const { w, dispatch } = pageWithEvents();
    const n = { triggers: 0, changes: 0 };
    registerMetaListener(w, n);
    vm.runInContext(code, w);
    registerMetaListener(w, n);
    dispatch('pageshow', { persisted: true });
    t('B8 running the snippet twice never double-wraps or breaks the block', n.triggers === 0 && n.changes === 0, n);
}

t('H12 the snippet has no // comment and no newline, so the optimize package cannot break it', !/\/\//.test(code) && !/\n/.test(code.trim()), code.slice(0, 80));
t('H13 it names no pixel id, container or site', !/\b\d{10,}\b|GTM-|https?:|hafsa/i.test(code));

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
