# Changelog

## Unreleased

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
