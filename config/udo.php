<?php

return [
    'auth_mode' => env('UDO_AUTH_MODE', 'disabled'),
    'showroom_staff_enabled' => env('UDO_SHOWROOM_STAFF_ENABLED', false),
    'warm_category_enabled' => (bool) env('UDO_WARM_CATEGORY_ENABLED', false),
    'display_timezone' => env('UDO_DISPLAY_TIMEZONE', 'Asia/Kolkata'),
    'trusted_proxies' => env('TRUSTED_PROXIES'),
    'token_lifetime_minutes' => 480,
];
