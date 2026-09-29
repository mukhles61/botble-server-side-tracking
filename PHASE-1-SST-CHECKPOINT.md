# Phase 1 — SST event stability — CHECKPOINT

Read this first after any interruption. Resume from **Exact next step**.

| | |
|---|---|
| Repository | `mukhles61/botble-server-side-tracking` |
| Base | `main` @ `13a2992` (Merge PR #13 feat/browser-purchase-toggle) |
| Branch | `fix/sst-phase1-event-stability` |
| Status | Implementation + verification done in the cloud session; committed on the branch (see git log). NOT merged, NOT deployed. |

## What was inspected

Every file of the plugin: provider, settings (`TrackingSettings`), `PageEvents`, `PayloadBuilder`, `FrontendScriptRenderer` +
`frontend/script.blade.php`, the gtm-script override, `GtmLoaderDeduplicator`, `NativeMetaPixelSuppressor`, `MetaPixelHistoryGuard`,
`BrowserEventController` / `BrowserEventService`, `MetaCapiClient`, `Ga4Client`, `PurchaseSender`, `PurchaseClaims`, `PurchaseEligibility`,
`PaymentObserver`, `OrderObserver`, the three `OrderPlacedEvent` listeners, `CorrectAddToCartTrackingQuantity`, `EventLogService`,
`LogsController` (retry / ignore / delete), `SettingsController` (test / arm), models, migrations, routes, docs and all tests.

There are **no queued jobs**: every Meta / GA4 call is synchronous (10 s timeout) inside the request that triggers it, so there is no queue
retry path. Purchase on **courier Delivered** works through the payment: the courier automation marks the order's payment `completed`,
`PaymentObserver` sends the Purchase.

## Event path map (after Phase 1)

| Event | event_id minted by | Browser | Server |
|---|---|---|---|
| PageView | storefront script `id()` per page load | `page_view` push -> GTM Meta tag; or plugin `fbq` (manage Meta ON and GTM not the owner) | beacon -> `BrowserEventService` -> CAPI, same id |
| ViewContent | PHP `PageEvents::mint()` on product render | id added to core `view_item` push -> GTM; or plugin `fbq` | beacon, same id |
| AddToCart | storefront script, on a CONFIRMED add | GTM: override `add_to_cart` push (+ id); no GTM: script fallback (`fbq` if managed) | beacon, same id |
| AddToCart (Buy Now) | storefront script, from the queued success response on the next page | script's own `add_to_cart` push | beacon, same id |
| InitiateCheckout | PHP, once per cart signature per checkout token | id added to core `begin_checkout` push | beacon, same id |
| Purchase | order code | script's own `purchase` push, only if Purchase Protection approves + DB claim + sessionStorage guard | `PurchaseSender` (payment completed / courier Delivered, order status triggers, instant payment, free order, Retry), claims + durable sent marker |

GTM loader: `GtmLoaderDeduplicator` removes the checkout-layout footer copy; tested one loader on home, product, checkout, both thank-you pages.

## Root causes found (and fixed)

1. **Server Purchase not durably idempotent.** `PurchaseClaims` lets a claim older than 120 s be taken over. After a SUCCESS the claim stayed
   set but aged out, so the only guard left was a successful row in `botble_sst_event_logs` -- which an admin can delete (Logs > Delete,
   Delete old logs). A later payment completed (courier Delivered again / re-sync), order status trigger or Retry then re-sent the order's
   Purchase. Reproduced against the baseline code: 2 Meta sends for one order. Fix: durable `meta_purchase_sent_at` / `ga4_purchase_sent_at`
   set on success, never cleared, checked first; legacy success logs self-heal into the marker; migration backfills. Browser 36 h Meta-window
   check reads it too.
2. **AddToCart content_ids = variation id.** ViewContent / InitiateCheckout / Purchase use the catalog id (variation -> parent,
   `PayloadBuilder::catalogIds`); AddToCart used the posted `id` (the variation's own id) on both halves. Fix: add-to-cart response carries
   `extra_data.sst_catalog_id`; both AddToCart paths use it; removed before `items[]` (GA4 unchanged).
3. **No AddToCart on GTM-less stores.** Only the gtm-script override (rendered by core only when GTM is on) handed confirmed adds to the plugin.
   Reproduced: baseline sends zero AddToCart without GTM. Fix: script handles `ecommerce.cart.added` itself unless the override set
   `window.botbleSstCartBridge`.
4. **Double browser Meta when GTM owns the Pixel but plugin defaults stay ON.** `browser_plugin_manage_meta` and `browser_inject_pixel_base`
   default ON; with *GTM owns the browser Meta Pixel* ON the GTM tags AND plugin `fbq` both fired (same id). Fix: that setting now wins
   (renderer only; stored settings untouched).
5. Housekeeping: duplicated `EncryptCookies::except()` call removed.
6. **(Final gate) Concurrent first triggers on an order without a claims row.** `order_id` is not unique and `row()`'s `firstOrCreate` is
   not atomic: racing triggers each inserted a row and each "won" its own row's claim -- 2-4 of 8 racing processes won on the BASELINE
   code (several server Purchases for one order), and an order left with two rows could never be claimed again under "exactly one
   row" (no Purchase). Affects only orders with no row when the trigger fires (admin-created / pre-plugin orders; checkout orders get
   their row at placement). Fix: every claim is decided on the order's canonical (oldest) row, one `UPDATE ... WHERE id = ?`; markers and
   "already claimed" read every row. 8-process race x 8 rounds: exactly 1 winner every round.

## Verified correct, left unchanged

- Browser event_id == server event_id for PageView / ViewContent / AddToCart / InitiateCheckout (same string posted in the beacon) and
  Purchase (order code on both). Distinct occurrences get distinct ids (timestamp + random; PHP `Str::random`).
- Purchase eligibility (payment must be completed), browser claim `browser_purchase_at`, sessionStorage per-order guard, blank-key release
  after every push (GTM persistent model), InitiateCheckout session gate, Buy Now queue (consumed once, 10 min expiry).
- Meta CAPI payload fields (event_name, event_time, event_id, action_source, event_source_url, user_data em/ph/ip/ua/fbp/fbc, custom_data,
  value, currency, test_event_code only in test mode). GA4: transaction_id = order code, client_id from `_ga`, purchase server-only.
- Browser endpoint refuses Purchase (403), validates input, rate limited.

## Files changed

- `database/migrations/2026_09_29_000001_add_purchase_sent_markers_to_botble_sst_payloads.php` (new, additive, backfill, reversible)
- `src/Services/PurchaseClaims.php`, `src/Services/PurchaseSender.php`, `src/Services/PurchaseEligibility.php`, `src/Models/TrackingPayload.php`
- `src/Listeners/CorrectAddToCartTrackingQuantity.php`
- `src/Services/FrontendScriptRenderer.php`, `src/Providers/BotbleServerSideTrackingServiceProvider.php`
- `resources/views/frontend/script.blade.php`, `resources/views/theme-overrides/views/ecommerce/includes/gtm-script.blade.php`,
  `resources/views/settings/index.blade.php` (help text only)
- `tests/Feature/PurchaseProtectionTest.php`, `tests/Feature/MetaDeduplicationTest.php`, `tests/js/frontend-script.test.js`
- `CHANGELOG.md`, `docs/META-DEDUPLICATION.md`, this file

## Tests performed (cloud session, no Botble install available)

- Real Blade views rendered with standalone `illuminate/view`; `node --check` on all variants incl. every newline removed (optimize
  package) and a hostile product name: all valid.
- `tests/js/frontend-script.test.js`: **87/87** (77 existing + 10 new). Control on baseline views: 7 new tests fail (bugs 2, 3 reproduced).
- `tests/js/pixel-history-guard.test.js`: **21/21**.
- End-to-end GTM path (real override + real SST script, both load orders): **10/10** -- one confirmed add = one `add_to_cart` push + one
  server copy, same event_id, catalog id, clean `items[]`.
- Purchase idempotency + migration against SQLite with the plugin's real migrations / `PurchaseClaims` / `EventLogService` /
  `PurchaseSender::sendOnce`: **18/18** (backfill, deleted logs + stale claim, legacy orders, failure retry, concurrency, rollback, and code
  deployed BEFORE `migrate`: works as before, no SQL error). Control on baseline code: the same order's Meta Purchase sent twice.
- Hardening after review: the sent markers switch themselves off until the migration has run (deploy order can't break the courier webhook
  or the thank-you page); the add-to-cart catalog lookup can never break the customer's add (failure = key absent, posted id used).
- `php -l` on every changed PHP file.

## Still requires verification in a Botble install (staging), then production

1. `vendor/bin/phpunit platform/plugins/botble-server-side-tracking/tests` -- all Feature tests incl. the new ones and
   `GtmLoaderDeduplicatorTest`, `Ga4CheckoutContractTest` (gtm-tags / ga4-container JS need their fixtures).
2. `php artisan migrate` -> confirm backfill: every order with a successful Meta Purchase log has `meta_purchase_sent_at`.
3. Meta Events Manager > Test Events: PageView / ViewContent / AddToCart (simple AND variation product) / InitiateCheckout each one Browser +
   one Server row, same Event ID, same content_ids; Buy Now; a GTM-less check if any store runs without GTM.
4. Courier Delivered on a test COD order -> one Purchase (Meta + GA4); re-send Delivered / re-save payment -> duplicate logged, nothing sent.
5. Page source: exactly one GTM loader; no second GTM snippet pasted in theme custom header (store configuration, not plugin code).
6. Settings of the live store: confirm *Google Tag Manager owns the browser Meta Pixel* matches reality (ON only if the GTM container has
   the Meta tags).

## Final deployment-readiness gate (2026-09-29)

Re-verified on the branch: checkpoint matches the code; `main` untouched; 17 SST-only files, no debug code, no secrets, no hard-coded
ids or domains; the only migration is additive (its `down()` drops only its own two columns). Re-ran: `node --check` on 7 rendered
variants (normal, GTM override, GTM-less, manage-on, pixel-injected, every newline removed) -- all valid; `frontend-script.test.js`
87/87; `pixel-history-guard.test.js` 21/21; GTM path end-to-end 10/10; Purchase idempotency harness 18/18; duplicate claims rows 3/3;
8-process claim race 8 rounds -- 1 winner each. Found and fixed root cause 6 above (`PurchaseClaims` only) + test
`testAnOrderWithTwoClaimsRowsStillGetsExactlyOnePurchase`.

NOT RUN -- requires a real Botble install: every `tests/Feature/*` PHPUnit test, `gtm-tags.test.js`, `ga4-container.test.js`.

## Staging failure: no AddToCart (fixed 2026-09-29)

Symptom on Hafsa Mart after deploying `3fc28a2`: Meta Test Events showed ViewContent (browser + server), InitiateCheckout (browser +
server) and Purchase (server), but no AddToCart at all.

Live diagnostic evidence (product page, before the page finished loading): `bridge: true`, `sstApi: true`, `loadFired: false`,
`gtmTrackedEventsInSource: 2` (one override copy: its `window.gtmTrackedEvents = window.gtmTrackedEvents || {}` line names it twice),
`cartAddedListeners: 3`. A real `ecommerce.cart.added` fired while load had not fired, with `detail` = `data, element, message,
extraData` and `extraData` = `{item_id: HM-VEP-01, item_name: Electric Vacuum Pump..., price: 550, quantity: 1}`. Shofy
(`platform/themes/shofy/assets/js/ecommerce.js`) dispatches that event synchronously after a successful add without `next_url`.

Root cause: the gtm-script override set `window.botbleSstCartBridge = true` while it was parsed (so the SST fallback stays silent) but
registered its `ecommerce.cart.added` listener inside `boot()`, which waits for `window.load`. An add before load found the bridge set
and no listener: no dataLayer push, no GTM Meta tag, no server copy. The Phase 1 tests always dispatched after boot, so they never saw it.

Fix: the existing listener (body unchanged) is registered once at parse time, outside `boot()`; `boot()` no longer registers it. Bridge,
1 s guards, event_id generation, `trackAddToCart()` payload, Buy Now watcher, the other `boot()` listeners and every other event are
unchanged. Files: the gtm-script override, new `tests/js/gtm-override-cart.test.js`, runner in `tests/Feature/FrontendScriptBehaviourTest.php`.

Tests: `gtm-override-cart.test.js` 14/14 (real override + real SST script, page still loading, both script orders, live event shape
and product: one add_to_cart + one server copy with the same `sst_AddToCart_` id before load, no extra listener / event when boot()
runs, a later add is exactly one more, 1 s repeat still suppressed); the same test against the pre-fix override: 2/14, AddToCart
lost exactly as live. `frontend-script.test.js` 87/87, `pixel-history-guard.test.js` 21/21, GTM path end-to-end 10/10, `node --check`
on 7 rendered variants incl. newline-removed: valid.

NOT RUN -- the required real Botble install / fixtures were unavailable in the cloud session: `gtm-tags.test.js` (needs fixtures
captured from real Botble pages) and the PHPUnit runners, including the new
`FrontendScriptBehaviourTest::testAnAddToCartBeforeWindowLoadIsTrackedOnceThroughTheGtmOverride`.

Still to verify on staging: click Add to cart before the product page finishes loading -> Meta Test Events shows one AddToCart Browser
row and one Server row with the same Event ID. Not investigated (by instruction): shared `gtmTrackedEvents` (mechanism #2), Buy Now
transport.

## Phase 2 notes (not implemented, by scope)

- Unique index on `botble_sst_payloads.order_id` (needs a migration that merges existing duplicate rows). Until then the canonical-row
  claim leaves a theoretical microseconds window on MySQL (a racer's MIN(id) read before a lower id's insert commits).

- Browser-event endpoint dedup is check-then-send on logs (two identical beacons racing can both send; Meta deduplicates same event_id).
- Canonical event contract should replace the dual PHP/JS id minting and the core-push enrichment.
- A client-side guard for a GTM snippet pasted manually in theme settings.
- Sends are synchronous in the request (courier webhook latency); a queued sender needs the same durable markers.

## Exact next step

Run step 1-2 of "Still requires verification" on staging with this branch; if green, open a PR `fix/sst-phase1-event-stability` -> `main`.
