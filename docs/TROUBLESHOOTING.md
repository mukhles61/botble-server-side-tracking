# Troubleshooting

- Meta says browser events are duplicated: disable Botble's built-in Facebook Pixel or disable plugin-managed browser events.
- GA4 purchase does not show: check that `_ga` cookie exists, Measurement ID and API Secret are correct, and the log response is HTTP 204.
- Purchase fires too early: make sure only payment completed trigger is enabled.
- Browser endpoint rejects events: confirm requests are JSON POST and allowed domains include the current host.
- Purchase cannot be sent from browser by design.
