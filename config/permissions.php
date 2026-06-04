<?php

return [
    [
        'name' => 'Botble Server Side Tracking',
        'flag' => 'botble-server-side-tracking.dashboard',
    ],
    [
        'name' => 'Dashboard',
        'flag' => 'botble-server-side-tracking.dashboard',
        'parent_flag' => 'botble-server-side-tracking.dashboard',
    ],
    [
        'name' => 'Logs',
        'flag' => 'botble-server-side-tracking.logs',
        'parent_flag' => 'botble-server-side-tracking.dashboard',
    ],
    [
        'name' => 'Settings',
        'flag' => 'botble-server-side-tracking.settings',
        'parent_flag' => 'botble-server-side-tracking.dashboard',
    ],
    [
        'name' => 'License',
        'flag' => 'botble-server-side-tracking.license',
        'parent_flag' => 'botble-server-side-tracking.dashboard',
    ],
];
