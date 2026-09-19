# Changelog

## Unreleased

- **Browser Purchase is emitted at most once per order per tab.** Back / Forward can restore an earlier order-success page from the browser cache with the Purchase descriptor still inlined, which pushed a second id-bearing `purchase` although the database claim was already used. The storefront script now sets a `sessionStorage` guard (`botble_sst_purchase_<order code>`) before it emits and a page that finds it emits nothing (unavailable storage fails open). Core's own inline `purchase` push (same-session orders) would replay the same way, so its Meta keys are now blank and the script push is the only id-bearing browser Purchase (the `push_datalayer` descriptor flag is gone). Server Meta / GA4 Purchase, claims, event ids and the ON/OFF switch are unchanged.
- The browser Purchase master switch is now shown as the positive **Browser Purchase** ON/OFF switch (was the inverted, confusing *Server-only Purchase*). Same stored setting (`disable_browser_purchase`, now saved as the inverse of the switch), so no migration and existing installs keep their behaviour: *Server-only Purchase* ON = Browser Purchase OFF. OFF disables the browser Purchase completely (no push, no tag, no request, no browser claim); server Meta and GA4 Purchase are never affected.
- **Purchase Protection: no Purchase before payment is confirmed, on the server AND in the browser.** One shared decision (`PurchaseEligibility`) is now asked by every Purchase path. Payment `completed` is mandatory for an automatic Purchase (order status processing / completed are additional conditions, never a substitute); denied states (failed / canceled / refunded / refunding / fraud payments, canceled / returned orders) never send; a free order is governed only by its channel's *Track free orders* switch. Before, the browser Purchase only checked one setting and fired on the first success-page render even while a COD payment was pending.
- New *Browser Purchase Protection* settings section (payment completed, order processing, order completed, manual only, track free orders; the existing *Server-only Purchase* switch is its master switch). Server settings keep their names and meaning. New installs and upgrades default to payment completed ON for the browser.
- Durable duplicate protection: one browser Purchase per order in the database (`browser_purchase_at`, claimed only after approval, so a pending render never uses it up and a cache clear cannot repeat it); one atomic claim per order per destination for the server, so Meta and GA4 are tracked separately (Meta ok + GA4 failed: only GA4 is retried) and racing triggers cannot double-send. New migration `2026_09_20_000001_add_purchase_claims_to_botble_sst_payloads`.
- A COD payment confirmed by an admin sends the server Purchase at once and no browser event is invented; a customer who later revisits the order-success page gets the browser Purchase once, unless the server Purchase is older than Meta's deduplication window (48 h minus a 12 h margin).
- The storefront script pushes the approved `purchase` itself when core did not (a revisit has no core push); never both. The Purchase keys stay blanked for anything not approved (the 6a05313 fix is intact).
- Payment completion re-evaluates every order, so an order moved to processing while pending is still sent once paid. Admin *Retry* only accepts failed logs and can never promote an unpaid order; *Send test Purchase* is isolated (Meta Test Mode only, `test_<code>` id, no GA4) and can no longer block a real Purchase; new *Arm browser Purchase* action for manual browser mode.
- Removed the dead *Block public Purchase requests* setting: the browser endpoint has always refused Purchase (HTTP 403); the settings page now says so.
- Tests: `PurchaseProtectionTest` (24 tests: pending / completed / COD / instant / free / processing / completed / manual / reload / back-forward / cache clear / same id / GA4 failure retry / concurrency / phantom Purchase), Purchase cases in `frontend-script.test.js` and `gtm-tags.test.js`. Existing tests now run in a rolled-back transaction and use payment-confirmed fixtures.

- **GA4: `docs/gtm/ga4-ecommerce-container.json`.** Importable GA4 `view_item` and `begin_checkout` tags for GTM (the live container only had `page_view` and `add_to_cart`). `begin_checkout` reuses the plugin's one-shot `event_id` gate, so reloading the checkout does not send a second one (core pushes it on every GET). GA4 `purchase` stays server-only on purpose and the fragment has no purchase tag: core's `google-ads-conversion` partial pushes an id-less `purchase` on every thank-you load. See `docs/META-DEDUPLICATION.md`, section GA4.
- Tests: `Ga4CheckoutContractTest` + `tests/js/ga4-container.test.js` (view_item, begin_checkout gate and reload, purchase server-only, Buy Now order, cart-state invariants) and back/forward cases in `pixel-history-guard.test.js`.

- **Fix: extra Meta PageView on Back / Forward.** Meta's pixel registers a `pageshow` listener that sends a PageView (`eid=ob3_plugin-set_...`) whenever a page is restored from the back/forward cache; it is outside the `disablePushState` switch. `MetaPixelHistoryGuard` now wraps only that listener so it ignores restores (same setting: *Prevent extra Meta PageViews on URL changes*). Every other listener and every `fbq` call is untouched.

- **Fix: a second, wrong browser Purchase on the thank-you page.** GTM keeps every dataLayer key until it is overwritten, and a Data Layer Variable reads that merged state. The plugin's `page_view` push (DOMContentLoaded) therefore overwrote GTM's `event_id` with the PageView id, and Botble's `google-ads-conversion` partial then pushed a second, id-less `purchase` on window load: the `SST Meta - Purchase` trigger ("`event_id` is not empty") passed on the stale PageView id and the still-stored `content_ids`, so Meta received a second Purchase whose event ID was `sst_PageView_...`. The storefront script now blanks the Meta keys (`event_id`, `content_ids`, `contents`, `content_type`, `content_name`, `num_items`, `meta_value`, `order_id`) right after each push it makes, and the dataLayer pushes the plugin marks as repeats (reloaded thank-you page, repeated checkout) carry those keys blank instead of omitting them. An event id can now only be read by the push that carries it. No GTM change is needed.
- Tests: the GTM emulator in `tests/js/gtm-tags.test.js` now models GTM's persistent data model and replays real pages in browser order (including a control run without the fix that must reproduce the bug). `MetaDeduplicationTest`'s `get()` helper was renamed `visit()` (it clashed with Laravel's `TestCase::get()` and stopped the suite from loading).
- Stop Meta's pixel from sending an extra, un-paired PageView on every `history.pushState` (product swatches, options and listing filters): a head script sets `fbq.disablePushState` before the pixel initialises. New setting *Prevent extra Meta PageViews on URL changes* (on by default).

- Meta browser + server deduplication for PageView, ViewContent, AddToCart, InitiateCheckout and Purchase: one canonical event ID per user action, shared by the dataLayer event (GTM Meta tag) and the server copy. See `docs/META-DEDUPLICATION.md`.
- AddToCart ids are minted when the add is confirmed, one per add (no shared slot); a failed add sends nothing.
- ViewContent fires only on product detail pages; InitiateCheckout only on the checkout page, once per cart.
- Browser Purchase (event ID = order code) paired with the server Purchase, available by turning OFF the existing *Server-only Purchase* setting (default unchanged: ON, server-only).
- `_fbp` / `_fbc` / `_ga` now reach the server (they were dropped by cookie encryption); brief, bounded wait for `_fbp` on first visits.
- New opt-in *Google Tag Manager owns the browser Meta Pixel* setting removes Botble's native Facebook Pixel code.
- `docs/gtm/meta-dedup-container.json`: importable GTM tags, triggers and variables.

## 1.0.0

- Initial release.
- Meta Conversions API support.
- GA4 Measurement Protocol support.
- Purchase tracking after payment completed.
- Browser Purchase protection.
- Event logs for sent, failed, and skipped events.
- Settings page.
- Dashboard.
- Deduplication for Meta and GA4 Purchase events.
