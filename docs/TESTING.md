# Testing Guide

1. Enable plugin and test mode.
2. Visit homepage and confirm Meta PageView Browser + Server deduplication.
3. Visit a product and confirm ViewContent Browser + Server deduplication.
4. Add to cart and confirm AddToCart Browser + Server deduplication.
5. Start checkout and confirm InitiateCheckout Browser + Server deduplication.
6. Place a COD order and confirm NO Purchase fires (browser or server) while the payment is pending, including on the thank-you page.
7. Move the order to processing / completed while the payment is still pending and confirm still no Purchase, even with those triggers on.
8. Confirm the payment (Admin > order > Confirm payment) and confirm the Meta Purchase server event and GA4 HTTP 204.
9. Reload the thank-you page, go back / forward, and save the payment/order again: no second Purchase (browser or server); duplicates are logged as skipped.
9b. COD after confirmation: open the order-success link again in a new session: the browser Purchase is sent once (Server-only Purchase OFF), with the order code as event id.
10. Disable Meta test mode and confirm `test_event_code` is absent.
11. Confirm the browser endpoint blocks Purchase with HTTP 403.
