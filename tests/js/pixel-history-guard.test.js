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

t('H12 the snippet has no // comment and no newline, so the optimize package cannot break it', !/\/\//.test(code) && !/\n/.test(code.trim()), code.slice(0, 80));
t('H13 it names no pixel id, container or site', !/\b\d{10,}\b|GTM-|https?:|hafsa/i.test(code));

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
