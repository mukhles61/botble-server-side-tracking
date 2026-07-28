<?php

namespace BotbleServerSideTracking\Plugin\LicenseManager\Http\Middleware;

use Closure;
use BotbleServerSideTracking\Plugin\LicenseManager\Support\LicenseSettingsKeys;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates a route behind an active license. Reads the cached
 * {slug}_license_is_active setting -- the same value the plugin's verify
 * command writes -- rather than calling the License Manager API directly,
 * so this never adds a live network round-trip to a hot path (feed
 * crawlers hit these repeatedly).
 *
 * Usage: ->middleware(RequireActiveLicense::class . ':your-plugin-slug')
 * The admin license page it points to must be registered as the route
 * name "{slug}.license".
 *
 * Vendored from https://github.com/mukhles61/hafsamart-license-manager --
 * see LicenseManagerClient's docblock for why.
 */
class RequireActiveLicense
{
    public function handle(Request $request, Closure $next, string $pluginSlug): Response
    {
        if (! (bool) setting(LicenseSettingsKeys::isActive($pluginSlug), false)) {
            $message = 'License required. Activate at ' . route("{$pluginSlug}.license");

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            return response($message, 403)->header('Content-Type', 'text/plain');
        }

        return $next($request);
    }
}
