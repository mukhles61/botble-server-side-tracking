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
11. Confirm the browser endpoint blocks Purchase with HTTP 403.
