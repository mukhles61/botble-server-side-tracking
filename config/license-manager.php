<?php

return [
    // Hardcoded so the plugin works out of the box on every install without
    // any .env setup. env() is only an optional override for rotating the
    // key later without shipping a new release. Never expose these two on
    // any settings page or form -- only the license code is admin-facing.
    //
    // PLACEHOLDER: this plugin doesn't have its own Product entry in
    // License Manager yet. Replace api_key/product_id below once one is
    // created -- until then every activate() call will fail against the
    // real license server.
    'api_url' => env('LICENSE_MANAGER_API_URL', 'https://license.hafsamart.com'),
    'api_key' => env('LICENSE_MANAGER_API_KEY_SERVER_SIDE_TRACKING', '01KYKY0HCF3G23TNE61P9TQ072'),
    'product_id' => env('LICENSE_MANAGER_PRODUCT_ID_SERVER_SIDE_TRACKING', 'CD15FDA9'),

    'verify_cache_hours' => 6,
];
