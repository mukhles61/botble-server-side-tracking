# Changelog

## Unreleased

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
