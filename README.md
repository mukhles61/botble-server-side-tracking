# Botble Server Side Tracking

![Botble Server Side Tracking](resources/images/marketplace-thumbnail.png)

Botble Server Side Tracking is a Botble CMS plugin for server-side Meta Conversions API and GA4 Measurement Protocol tracking. It is designed for Botble Ecommerce stores that need safer purchase tracking, browser event deduplication, and protection against fake COD order conversion noise.

## What It Does

- Sends retargeting events from the browser and optionally mirrors them server-side.
- Sends Purchase events server-side after payment is completed.
- Blocks Purchase events from the public browser endpoint.
- Stores checkout attribution payloads when an order is placed.
- Records sent, failed, and duplicate-skipped event logs.
- Provides an admin dashboard, logs page, and settings page.

## Requirements

- Botble CMS `7.4.0` or newer.
- Botble Ecommerce plugin active.
- Botble Payment plugin active for payment-completed Purchase tracking.
- Meta Pixel ID and Meta server access credential for Meta server events.
- GA4 Measurement ID and GA4 API secret for GA4 server Purchase events.

## Support

- Email: [info@mshp.me](mailto:info@mshp.me)
- WhatsApp: +8801707931900

## Installation

1. Upload this folder to:

   ```text
   platform/plugins/botble-server-side-tracking
   ```

2. From the Botble site root, discover and activate the plugin:

   ```bash
   php artisan cms:plugin:discover
   php artisan cms:plugin:activate botble-server-side-tracking
   php artisan migrate --force
   php artisan optimize:clear
   php artisan cache:clear
   php artisan route:clear
   php artisan view:clear
   php artisan config:clear
   ```

3. Open the admin panel and configure the plugin settings.

## License Activation

Production tracking requires an active license. Open:

```text
Admin > Botble Server Side Tracking > License
```

Use the default license server URL:

```text
https://license.mshp.me
```

Enter the license key, optionally enter the licensed email, and click **Activate License**. The plugin sends the license key, product slug `botble-server-side-tracking`, normalized domain, site URL, and plugin version to the license server. The license key is stored only in protected Botble settings and is never printed into frontend JavaScript.

Use **Refresh License Status** to check the live server on demand. Use **Deactivate License** before moving the license to another domain.

The command below is safe for cPanel cron and only checks when the configured interval is due:

```bash
php artisan botble-sst:license-check
```

The default check interval is 24 hours. Normal Meta/GA4 tracking uses the cached local license status and does not call the license server for every event.

If the license server is unreachable, the plugin uses the last successful check date. Tracking can continue in grace status until the hard-stop window expires. Expired, suspended, invalid, product inactive, or domain mismatch responses disable tracking immediately while keeping settings and logs visible.

## Activation

You can activate the plugin from Botble Admin > Plugins, or with Artisan:

```bash
php artisan cms:plugin:activate botble-server-side-tracking
```

After activation, confirm these routes exist:

- `/admin/botble-server-side-tracking/dashboard`
- `/admin/botble-server-side-tracking/settings`
- `/admin/botble-server-side-tracking/logs`
- `POST /botble-server-side-tracking/event`

## Settings Guide

Recommended staging settings:

- Enable plugin: ON
- Enable Meta tracking: ON
- Enable Meta test mode: ON while testing
- Enable GA4: ON
- Enable GA4 debug mode: ON while testing
- Trigger Purchase on payment completed: ON
- Trigger Purchase on order processing: OFF
- Trigger Purchase on order completed: OFF
- Disable browser Purchase: ON
- Browser event scripts: OFF until routes/settings are confirmed, then ON
- Require JSON POST: ON
- Block public Purchase requests: ON

## Meta CAPI Setup

1. Create or select a Meta Pixel in Events Manager.
2. Generate a Conversions API access token.
3. Add the Pixel ID and server access credential in plugin settings.
4. For staging, enable Meta test mode and add the test event code from Events Manager.
5. Verify that browser and server events share the same event ID for deduplication.

## GA4 Measurement Protocol Setup

1. Open the GA4 property Admin area.
2. Create a Measurement Protocol API secret for the web data stream.
3. Add the GA4 Measurement ID and API secret in plugin settings.
4. Enable GA4 debug mode during staging.
5. Confirm Purchase requests return HTTP 204 and use the order code as `transaction_id`.

## COD Fake Order Protection

The plugin does not send Purchase when an order is merely placed. It saves a pending attribution payload first. By default, Purchase is sent only when the payment status becomes completed. This prevents unpaid COD orders and fake checkout submissions from being counted as paid purchases.

Order processing and order completed triggers are available as settings, but should remain OFF unless the store intentionally wants those statuses to send Purchase.

## Event Flow

Browser and optional server mirror events:

- PageView
- ViewContent
- AddToCart
- InitiateCheckout

Server-only event:

- Purchase after payment completed

Browser Purchase is blocked by the frontend script and by the public endpoint.

## Deduplication

Meta deduplication uses the same generated browser `eventID` and server `event_id` for browser/server retargeting events. Purchase uses the Botble order code as `event_id`.

GA4 Purchase uses the Botble order code as `transaction_id`. Duplicate Purchase sends are skipped by checking successful event logs and sent payload status.

## Troubleshooting

- If admin routes are missing, run `php artisan cms:plugin:discover` and clear route/cache files.
- If the public endpoint returns a CSRF/session error, confirm the plugin service provider is loaded and cache is cleared.
- If Meta events fail, verify Pixel ID, server access credential, Graph API version, and test event code.
- If GA4 does not show Purchase, confirm the Measurement ID, API secret, debug mode, and that the response status is 204.
- If duplicate browser events appear, confirm old manual tracking scripts are disabled and only one Pixel integration is managing browser events.
- If tracking is disabled by license, open the License page and refresh the status. Check the license message, licensed domain, last checked time, and last successful check time.
- If the site is in grace status, confirm the server can reach `https://license.mshp.me` and run `php artisan botble-sst:license-check --force`.

## Update Safety

This plugin is self-contained under `platform/plugins/botble-server-side-tracking`. It does not require edits to Botble Ecommerce core files or Shofy theme files. After Botble, Ecommerce, or theme updates, run plugin discovery, clear cache, and verify routes/settings.

## Security Warning

Never expose Meta server access credentials or GA4 API secrets in frontend JavaScript, theme templates, public files, or client-side config. Keep these values only in protected Botble settings and server-side code.

