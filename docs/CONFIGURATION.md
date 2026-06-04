# Configuration Guide

Open `admin/botble-server-side-tracking/settings`.

- Enable the plugin.
- Add Meta Pixel ID and Meta CAPI access token.
- Add GA4 Measurement ID and GA4 API Secret.
- Keep browser Purchase disabled.
- Keep the default purchase trigger as payment completed for COD fake order protection.
- Use Meta test mode only while testing. Disable it before production tracking.

Allowed domains can be one domain per line or comma-separated.

## License

Open `admin/botble-server-side-tracking/license`.

- License Server URL: `https://license.mshp.me`
- Product Slug: `botble-server-side-tracking`
- Check Interval Hours: `24`
- Grace Period Days: `7`
- Hard Stop Days: `14`
- Request Timeout Seconds: `5`

Click **Activate License** after entering the license key. Click **Refresh License Status** when you want an immediate remote check. Click **Deactivate License** before moving the activation to a different domain.

Normal tracking does not call the license server. It uses cached Botble settings and only checks remotely during activation, manual refresh, the scheduled command, or when an admin page detects that the last check is older than the configured interval.

For cPanel cron, run:

```bash
php artisan botble-sst:license-check
```

The command is non-fatal when the license server is down. It updates local settings and prints the current cached status.
