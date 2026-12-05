<?php

return [
    'auth_mode' => env('UDO_AUTH_MODE', 'disabled'),
    'showroom_staff_enabled' => env('UDO_SHOWROOM_STAFF_ENABLED', false),
    'warm_category_enabled' => (bool) env('UDO_WARM_CATEGORY_ENABLED', false),
    'display_timezone' => env('UDO_DISPLAY_TIMEZONE', 'Asia/Kolkata'),
    'trusted_proxies' => env('TRUSTED_PROXIES'),
    'token_lifetime_minutes' => 480,
    'hash_key' => env('UDO_HASH_KEY'),
    'public_url' => env('UDO_PUBLIC_URL'),
    'qr_expiry_mode' => env('UDO_QR_EXPIRY_MODE', 'end_of_day_ist'),
    'qr_expiry_hours' => is_numeric(env('UDO_QR_EXPIRY_HOURS')) ? (int) env('UDO_QR_EXPIRY_HOURS') : null,
    'lead_number_visibility' => env('UDO_LEAD_NUMBER_VISIBILITY', 'masked'),
    'whatsapp_driver' => env('UDO_WHATSAPP_DRIVER', 'fake'),
    'whatsapp_access_token' => env('UDO_WHATSAPP_ACCESS_TOKEN'),
    'whatsapp_phone_number_id' => env('UDO_WHATSAPP_PHONE_NUMBER_ID'),
    'whatsapp_graph_version' => env('UDO_WHATSAPP_GRAPH_VERSION'),
    'whatsapp_app_secret' => env('UDO_WHATSAPP_APP_SECRET'),
    'whatsapp_verify_token' => env('UDO_WHATSAPP_VERIFY_TOKEN'),
    'faq' => [
        'enabled' => (bool) env('UDO_WHATSAPP_FAQ_ENABLED', false),
        'openai_key' => env('UDO_FAQ_OPENAI_API_KEY'),
        'openai_model' => env('UDO_FAQ_OPENAI_MODEL'),
    ],
    'slot_strategy' => env('UDO_SLOT_STRATEGY', 'staff_assigned'),
    'catalog_disk' => env('UDO_CATALOG_DISK', 'local'),
];
