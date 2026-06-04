# Troubleshooting

- Meta says browser events are duplicated: disable Botble's built-in Facebook Pixel or disable plugin-managed browser events.
- GA4 purchase does not show: check that `_ga` cookie exists, Measurement ID and API Secret are correct, and the log response is HTTP 204.
- Purchase fires too early: make sure only payment completed trigger is enabled.
- Browser endpoint rejects events: confirm requests are JSON POST and allowed domains include the current host.
- Purchase cannot be sent from browser by design.
- License not activated: tracking is disabled until a valid license is activated from the plugin License page.
- License invalid, expired, suspended, product inactive, or domain mismatch: tracking is disabled immediately. Refresh the license status and compare the licensed domain with the current site domain.
- License server unreachable: the plugin enters grace status if there was a recent successful check. Confirm the server can reach `https://license.mshp.me`.
- Grace period expired: tracking remains disabled until the license server can be reached and returns an active status.
- Cron check: run `php artisan botble-sst:license-check` from the Botble root. Use `--force` only when you need an immediate remote refresh.
