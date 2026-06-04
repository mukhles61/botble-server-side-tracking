# Testing Guide

1. Enable plugin and test mode.
2. Visit homepage and confirm Meta PageView Browser + Server deduplication.
3. Visit a product and confirm ViewContent Browser + Server deduplication.
4. Add to cart and confirm AddToCart Browser + Server deduplication.
5. Start checkout and confirm InitiateCheckout Browser + Server deduplication.
6. Place a COD order and confirm no Purchase fires.
7. Confirm order or processing and confirm no Purchase fires when only payment completed is enabled.
8. Mark payment completed and confirm Meta Purchase server event and GA4 HTTP 204.
9. Save payment/order again and confirm duplicate skipped logs.
10. Disable Meta test mode and confirm `test_event_code` is absent.

## License QA

Use `Http::fake()` in a Botble/Laravel test harness before testing against the live server.

1. No license key: `canTrack()` is false.
2. Valid activation response: status becomes `active` and `canTrack()` is true.
3. Tracking after a fresh active check: no remote license call is made.
4. Last check older than 24 hours: `checkRemoteIfDue()` calls the license server.
5. Timeout within grace: status becomes `grace` and `canTrack()` is true.
6. Timeout beyond hard-stop days: `canTrack()` is false.
7. Suspended response: tracking is disabled immediately.
8. Expired response: tracking is disabled immediately.
9. Domain mismatch/domain not activated response: tracking is disabled immediately.
10. Browser endpoint blocks PageView, ViewContent, AddToCart, and InitiateCheckout with HTTP 403 when the cached license is invalid.
11. Browser endpoint blocks Purchase with HTTP 403.
12. Purchase sender records skipped Meta/GA4 logs when the cached license is invalid.
13. Valid license allows Meta CAPI and GA4 sends.

Only test against `https://license.mshp.me` with a real license key provided by the license owner. Do not print the license key in frontend source, logs, screenshots, or issue reports.
