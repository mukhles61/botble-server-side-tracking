# Troubleshooting

- Meta says browser events are duplicated: disable Botble's built-in Facebook Pixel or disable plugin-managed browser events.
- GA4 purchase does not show: check that `_ga` cookie exists, Measurement ID and API Secret are correct, and the log response is HTTP 204.
- Purchase fires too early: it cannot fire before the payment is confirmed (browser or server). If one did, check the order's Payment status and the Logs; the order status triggers only add conditions on top of a confirmed payment.
- No browser Purchase after a COD payment was confirmed: expected. The customer is usually no longer on the site; the server Purchase covers it. The browser Purchase is sent only when the customer opens the order-success page again, and not later than 36 hours after the server Purchase (Meta deduplication window).
- Browser endpoint rejects events: confirm requests are JSON POST and allowed domains include the current host.
- Purchase cannot be sent from browser by design.
